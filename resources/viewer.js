(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const {title, schema} = JSON.parse($('data').textContent);
  const {tables, edges, warnings} = schema;
  const viewport = $('viewport'), world = $('world'), canvas = $('lines');
  const ctx = canvas.getContext('2d');
  const mobile = matchMedia('(max-width:760px)');
  const nodes = new Map();
  const colors = ['blue', 'mint', 'purple'];
  const theme = name => getComputedStyle(document.documentElement).getPropertyValue('--'+name).trim();
  const number = (n, word) => n+' '+word+(n===1?'':'s');
  const clamp = (n,min,max) => Math.max(min,Math.min(n,max));
  const drawText = (tag, value, cls='', parent=null) => {
    const el = document.createElement(tag);
    el.className = cls;
    el.textContent = value;
    if (parent) parent.append(el);
    return el;
  };
  const icon = (cls,parent) => drawText('span','','ico '+cls,parent);
  const size = () => ({w:viewport.clientWidth,h:viewport.clientHeight});
  let x=0, y=0, z=1, selected=null, focus=null, toastTimer;
  const view = {visible:[], links:[]};
  $('project').textContent = title;
  document.title = title+' · Schema Visualizr';
  $('warnings').hidden = !warnings.length;
  $('warnings').textContent = number(warnings.length,'warning');
  const summary = [number(tables.length,'table'),number(tables.reduce((a,t)=>a+t.columns.length,0),'column'),
    number(edges.filter(e=>e.kind==='foreign').length,'foreign key')];
  const inferred = edges.filter(e=>e.kind==='eloquent').length;
  if (inferred) summary.push(number(inferred,'Eloquent link'));
  $('stats').textContent = summary.join('   ·   ');
  $('empty').hidden = tables.length>0;

  function toast(text) {
    $('toast').textContent=text;
    $('toast').hidden=false;
    clearTimeout(toastTimer);
    toastTimer=setTimeout(()=> $('toast').hidden=true,3000);
  }
  function tags(c) {
    return [c.primary&&'PK',c.foreign&&'FK',c.unique&&!c.primary&&'UK'].filter(Boolean);
  }
  const types = c => c.type.replace('bigInteger unsigned','bigint unsigned').replace('integer unsigned','int unsigned');
  const fieldY = (n,cols) => {
    const i=n.t.columns.findIndex(c=>c.name===cols[0]);
    return n.y+(i<0?22:65+i*30);
  };
  function makeCard(t) {
    const card=drawText('article','','card',world);
    card.dataset.table=t.name;
    card.tabIndex=0;
    card.setAttribute('role','button');
    card.setAttribute('aria-label','Inspect '+t.name);
    const h=drawText('div','','heading',card);
    icon('grid-icon',h);
    drawText('span',t.name,'',h).title=t.name;
    drawText('span',t.columns.length,'count',h);
    const body=drawText('div','','fields',card);
    if (!t.columns.length) drawText('div','No migration columns','empty-note',body);
    for (const col of t.columns) {
      const row=drawText('div','','field',body);
      row.title=col.name+' · '+col.type+(col.nullable?' · Nullable':'');
      const badges=drawText('span','','tags',row);
      for (const tag of tags(col)) drawText('span',tag,'tag '+tag.toLowerCase(),badges);
      const name=drawText('span',col.name,'name',row);
      if (col.nullable) drawText('span','?','nullable',name);
      drawText('span',types(col),'type',row);
    }
    const n={t,card,x:0,y:0,w:0,h:0,neighbors:new Set()};
    nodes.set(t.name,n);
    card.addEventListener('keydown',ev=>{
      if (ev.key==='Enter'||ev.key===' ') {ev.preventDefault();inspect(n);}
    });
  }
  tables.forEach(makeCard);
  for (const e of edges) {
    const a=nodes.get(e.from), b=nodes.get(e.to);
    if (a!==b) {a.neighbors.add(b);b.neighbors.add(a);}
  }
  function measure() {
    const width = Math.max(278,...tables.map(t=>Math.max(t.name.length*9+78,...t.columns.map(c=>c.name.length*7.7+types(c).length*7.6+82+Math.max(0,tags(c).length-1)*27))));
    for (const n of nodes.values()) {
      n.w=Math.min(520,Math.ceil(width));
      n.card.style.width=n.w+'px';
      n.h=n.card.offsetHeight||56+Math.max(1,n.t.columns.length)*30;
    }
  }

  // Keep connected tables together. Place high-degree tables first and give their
  // first neighbors adjacent positions. Disconnected components follow in name order.
  function orderNodes() {
    const pending=new Set(nodes.values()), result=[];
    const degree=(a,b)=>b.neighbors.size-a.neighbors.size || a.t.name.localeCompare(b.t.name);
    while (pending.size) {
      const queue=[[...pending].sort(degree)[0]];
      while(queue.length) {
        const n=queue.shift();
        if (!pending.delete(n)) continue;
        result.push(n);
        queue.push(...[...n.neighbors].filter(m=>pending.has(m)).sort(degree));
      }
    }
    return result;
  }
  function arrange() {
    measure();
    const items=orderNodes(), count=items.length;
    if (!count) return;
    const cols = count<=3 ? count : count===4 ? 2 : count<=6 ? 3 : Math.ceil(Math.sqrt(count*1.25));
    const gap=110, rowGap=95, w=items[0].w;
    const rows=Array.from({length:Math.ceil(count/cols)},()=>[]);
    if (count>=5 && count<=6) {
      const [hub,...rest]=items;
      const leaves=rest.filter(n=>hub.neighbors.has(n)&&n.neighbors.size===1);
      const branch=rest.filter(n=>!leaves.includes(n));
      rows[0]=[leaves.shift()||branch.shift(),hub,leaves.shift()||branch.shift()];
      rows[1]=[...branch,...leaves];
      if (rows[1].length===3 && !rows[1][1].neighbors.has(rows[1][2]) && rows[1][0].neighbors.has(rows[1][2])) {
        [rows[1][0],rows[1][1]]=[rows[1][1],rows[1][0]];
      }
      const right=rows[1].find(n=>hub.neighbors.has(n));
      if (right && rows[1][0]===right) rows[1].reverse();
    } else {
      items.forEach((n,i)=>rows[Math.floor(i/cols)].push(n));
      if (count===3) [rows[0][0],rows[0][1]]=[rows[0][1],rows[0][0]];
    }
    let top=0;
    rows.forEach(row=>{
      const height=Math.max(...row.map(n=>n.h));
      row.forEach((n,i)=>{
        n.x=(i+(cols-row.length)/2)*(w+gap);
        n.y=top+(height-n.h)/2;
        n.color=colors[Math.min(2,n.neighbors.size===0?2:n.t.columns.some(c=>c.foreign)?(n.neighbors.size===1?2:0):1)];
        n.card.classList.add(n.color);
      });
      top+=height+rowGap;
    });
    list();
    fit();
  }
  const bounds = () => {
    const a=view.visible;
    if (!a.length) return {l:0,t:0,w:1,h:1};
    const l=Math.min(...a.map(n=>n.x)), t=Math.min(...a.map(n=>n.y));
    return {l,t,w:Math.max(...a.map(n=>n.x+n.w))-l,h:Math.max(...a.map(n=>n.y+n.h))-t};
  };
  function fit() {
    const b=bounds(), s=size();
    const pad=mobile.matches?16:68;
    z=clamp(Math.min((s.w-2*pad)/b.w,(s.h-70)/b.h),.045,1.15);
    x=(s.w-b.w*z)/2-b.l*z;
    y=(s.h-b.h*z)/2-b.t*z;
    render();
  }
  function zoom(next,px=size().w/2,py=size().h/2) {
    next=clamp(next,.035,2.8);
    x=px-(px-x)*next/z; y=py-(py-y)*next/z; z=next;
    render();
  }
  function update() {
    const visible = focus ? new Set([focus,...focus.neighbors]) : new Set(nodes.values());
    view.visible=[...visible];
    view.links=edges.filter(e=>$(e.kind).checked&&visible.has(nodes.get(e.from))&&visible.has(nodes.get(e.to)));
    for (const n of nodes.values()) n.card.hidden=!visible.has(n);
    $('clear').hidden=!focus;
    render();
  }
  function render() {
    world.style.transform='translate('+x+'px,'+y+'px) scale('+z+')';
    $('percent').textContent=Math.round(z*100)+'%';
    for (const n of view.visible) {
      n.card.style.transform='translate('+n.x+'px,'+n.y+'px)';
      n.card.classList.toggle('selected',n===selected);
    }
    const {w,h}=size(), ratio=window.devicePixelRatio||1;
    if (canvas.width!==Math.round(w*ratio)||canvas.height!==Math.round(h*ratio)) {
      canvas.width=Math.round(w*ratio);canvas.height=Math.round(h*ratio);
      canvas.style.width=w+'px';canvas.style.height=h+'px';
    }
    ctx.setTransform(ratio,0,0,ratio,0,0);
    ctx.clearRect(0,0,w,h);
    ctx.translate(x,y);ctx.scale(z,z);
    drawLinks(ctx);
  }
  function drawLinks(c) {
    const lanes=new Map();
    const css={wire:theme('wire'),model:theme('model'),paper:theme('paper'),text:theme('text'),base:theme('base')};
    for (const e of view.links) {
      const a=nodes.get(e.from), b=nodes.get(e.to);
      const ay=fieldY(a,e.columns),by=fieldY(b,e.references);
      const dx=b.x-a.x, dy=b.y-a.y;
      const id=JSON.stringify([a.t.name,b.t.name].sort());
      const count=lanes.get(id)||0;
      lanes.set(id,count+1);
      const offset=18*count;
      let pts;
      if (a===b) {
        const side=a.x+a.w+34+offset;
        pts=[[a.x+a.w,ay],[side,ay],[side,by],[a.x+a.w,by]];
        if (ay===by) pts[2][1]-=25,pts[3][1]-=25;
      } else if (Math.abs(dx)>a.w+36 && Math.abs(dy)<Math.max(a.h,b.h)*.6) {
        const ax=dx>0?a.x+a.w:a.x, bx=dx>0?b.x:b.x+b.w;
        const mid=(ax+bx)/2+offset;
        pts=[[ax,ay],[mid,ay],[mid,by],[bx,by]];
      } else if (Math.abs(dx)<a.w*.6 && Math.abs(dy)>Math.min(a.h,b.h)) {
        const ax=a.x+a.w/2+offset, bx=b.x+b.w/2+offset;
        const ay=dy>0?a.y+a.h:a.y,by=dy>0?b.y:b.y+b.h;
        const mid=(ay+by)/2;
        pts=[[ax,ay],[ax,mid],[bx,mid],[bx,by]];
      } else {
        const sign=dx>=0?1:-1, rise=dy>0?1:-1;
        const ax=sign>0?a.x+a.w:a.x, bx=sign>0?b.x:b.x+b.w;
        const aa=ax+sign*(32+offset), bb=bx-sign*(32+offset);
        const mid=(a.y+(rise>0?a.h:0)+b.y+(rise>0?0:b.h))/2;
        pts=[[ax,ay],[aa,ay],[aa,mid],[bb,mid],[bb,by],[bx,by]];
      }
      const color=e.kind==='foreign'?css.wire:css.model;
      c.save();
      c.globalAlpha=selected&&selected!==a&&selected!==b ? .42 : 1;
      c.lineWidth=selected===a||selected===b?2.5:1.8;
      c.strokeStyle=color;c.fillStyle=color;
      c.lineJoin='round'; c.lineCap='round';
      c.setLineDash(e.kind==='foreign'?[]:[6,5]);
      c.beginPath();c.moveTo(...pts[0]);
      for (let i=1;i<pts.length-1;i++) {
        const p=pts[i-1],v=pts[i],q=pts[i+1];
        const d1=Math.hypot(p[0]-v[0],p[1]-v[1]),d2=Math.hypot(q[0]-v[0],q[1]-v[1]);
        if (!d1||!d2) {c.lineTo(...v);continue;}
        const r=Math.min(9,d1/2,d2/2);
        c.lineTo(v[0]+(p[0]-v[0])*r/d1,v[1]+(p[1]-v[1])*r/d1);
        c.quadraticCurveTo(...v,v[0]+(q[0]-v[0])*r/d2,v[1]+(q[1]-v[1])*r/d2);
      }
      c.lineTo(...pts.at(-1));c.stroke();c.setLineDash([]);
      for (const [i,head] of [[0,e.cardinality[0]],[pts.length-1,e.cardinality[2]]]) {
        const p=pts[i],q=pts[i===0?1:i-1];
        const len=Math.hypot(q[0]-p[0],q[1]-p[1])||1;
        const ux=(q[0]-p[0])/len,uy=(q[1]-p[1])/len;
        c.beginPath();c.arc(...p,3.5,0,2*Math.PI);c.fill();
        c.fillStyle=css.paper;c.strokeStyle=color;
        const cx=p[0]+ux*16,cy=p[1]+uy*16;
        c.beginPath();c.arc(cx,cy,9,0,Math.PI*2);c.fill();c.lineWidth=1.2;c.stroke();
        c.fillStyle=color;c.font='600 11px Arial';c.textAlign='center';c.textBaseline='middle';c.fillText(head,cx,cy+.5);
      }
      c.restore();
    }
  }
  function showSide(open) {
    $('side').hidden=!open;
    $('toggle').setAttribute('aria-expanded',String(open));
  }
  function tab(details) {
    $('tables').setAttribute('aria-pressed',String(!details));
    $('details').setAttribute('aria-pressed',String(details));
    $('browse').hidden=details;
    $('info').hidden=!details;
    showSide(true);
  }
  function list() {
    const query=$('search').value.toLowerCase().trim();
    const container=$('list');
    container.replaceChildren();
    for (const n of nodes.values()) {
      if (query&&!n.t.name.toLowerCase().includes(query)&&!n.t.columns.some(c=>c.name.toLowerCase().includes(query))) continue;
      const row=drawText('button','','table-row '+n.color+(n===selected?' active':''),container);
      icon('grid-icon',row);
      drawText('strong',n.t.name,'',row);
      drawText('span',n.t.columns.length,'count',row);
      row.title=n.t.name;
      row.onclick=()=>inspect(n,true);
    }
    if (!container.childElementCount) drawText('p',query?'No matches.':'No tables found.','muted',container);
  }
  function inspect(n,center=false) {
    if (focus&&!view.visible.includes(n)) {focus=null;update();}
    selected=n;
    list();
    const t=n.t,info=$('info');
    info.replaceChildren();
    drawText('h1',t.name,'',info);
    const models=t.models.map(m=>m.class).join(', ');
    drawText('div',models||'No matching Eloquent model','muted',info);
    for (const m of t.models) {
      drawText('div',m.file+' · Key: '+m.key+(m.connection?' · '+m.connection:''),'muted',info);
    }
    const btn=drawText('button',focus===n?'Show all tables':'Focus on related tables','',info);
    btn.onclick=()=>{
      focus=focus===n?null:n;
      update();fit();inspect(n);
      if (mobile.matches) showSide(false);
    };
    drawText('h2',number(t.columns.length,'column'),'',info);
    for (const col of t.columns) {
      const d=drawText('details','','',info);
      const row=drawText('summary','','row',d);
      drawText('span',col.name,'',row);
      drawText('span',tags(col).join(' · ')||col.type,'muted',row);
      const flags=[col.type,col.nullable?'Nullable':'Required',col.auto?'Auto-increment':''].filter(Boolean);
      drawText('p',flags.join(' · '),'',d);
      if (col.values.length) drawText('p',col.values.join(', '),'',d);
      drawText('div',col.file+':'+col.line,'muted',d);
    }
    const links=edges.filter(e=>e.from===t.name||e.to===t.name);
    if (links.length) drawText('h2','Relationships','',info);
    for (const e of links) {
      const block=drawText('div','','link',info);
      const other=e.from===t.name?e.to:e.from;
      const key=e.kind==='foreign'?'Foreign key':'Eloquent only';
      drawText('div',key+' · '+e.cardinality,'muted',block);
      const label=(name,cols)=>name+(cols.length?'.'+cols.join(', '):'');
      const start=label(e.from,e.columns),end=label(e.to,e.references);
      if (e.from===t.name) {
        drawText('span',start+' → ','',block);
        drawText('button',end,'',block).onclick=()=>inspect(nodes.get(other),true);
      } else {
        drawText('button',start,'',block).onclick=()=>inspect(nodes.get(other),true);
        drawText('span',' → '+end,'',block);
      }
      const rules=[e.onDelete?'On delete: '+e.onDelete:'',e.onUpdate?'On update: '+e.onUpdate:''].filter(Boolean);
      if (rules.length) drawText('div',rules.join(' · '),'muted',block);
      if (e.kind==='foreign') drawText('div',e.name+' · '+e.file+':'+e.line,'muted',block);
      for (const r of e.relations) drawText('div',r.class.split('\\').at(-1)+'::'+r.method+'() · '+r.type,'muted',block);
    }
    if (t.relations.length) drawText('h2','Model methods','',info);
    for (const r of t.relations) {
      drawText('p',r.method+'() · '+r.type+' → '+(r.to||r.morph+' (polymorphic)'),' ',info);
      drawText('div',r.file+':'+r.line+(r.pivot?' · Via '+r.pivot:''),'muted',info);
    }
    if (t.indexes.length) drawText('h2','Indexes','',info);
    for (const idx of t.indexes) drawText('p',idx.type+' · '+idx.columns.join(', '),'',info);
    if (t.migrations.length) drawText('h2','Migrations','',info);
    for (const file of t.migrations) drawText('div',file,'muted',info);
    tab(true);
    info.scrollTop=0;
    if (center) {
      if (mobile.matches) showSide(false);
      z=clamp(z,.85,Math.max(.55,Math.min(1.15,(size().w-34)/n.w)));
      x=(size().w-z*n.w)/2-n.x*z;y=(size().h-z*n.h)/2-n.y*z;
    }
    render();
  }
  function download(blob,filename) {
    const url=URL.createObjectURL(blob);
    const a=document.createElement('a');
    a.href=url;a.download=filename;a.click();
    setTimeout(()=>URL.revokeObjectURL(url),5000);
  }
  function exportPng() {
    const b=bounds(), pad=70, w=b.w+2*pad,h=b.h+2*pad;
    const ratio=Math.min(2,8192/Math.max(w,h),Math.sqrt(24000000/(w*h)));
    const out=document.createElement('canvas');
    out.width=Math.ceil(w*ratio);out.height=Math.ceil(h*ratio);
    const c=out.getContext('2d');
    c.scale(ratio,ratio);c.fillStyle=theme('base');c.fillRect(0,0,w,h);
    c.translate(pad-b.l,pad-b.t);
    drawLinks(c);
    const text=(str,tx,ty,font,color,align='left',max=undefined)=>{
      c.textAlign=align;c.fillStyle=theme(color);c.font=font;c.textBaseline='middle';
      c.fillText(str,tx,ty,max);
    };
    for(const n of view.visible) {
      const {x,y,w,h,t}=n;
      c.fillStyle=theme('paper');c.strokeStyle=theme('border');
      c.beginPath();c.roundRect(x,y,w,h,10);c.fill();c.stroke();
      c.fillStyle=theme(n.color);c.beginPath();c.roundRect(x,y,w,44,[10,10,0,0]);c.fill();
      text(t.name,x+15,y+22,'bold 16px Arial',n.color+'-ink','left',w-50);
      text(t.columns.length,x+w-14,y+22,'12px Arial',n.color+'-ink','right');
      t.columns.forEach((col,i)=>{
        const cy=y+65+i*30;
        const keys=tags(col);
        let left=14;
        for(const key of keys) {
          text(key,x+left,cy,'bold 11px Arial',key==='PK'?'key':key==='FK'?'fk':'uk');
          left+=27;
        }
        const type=$('types').checked?types(col):'';
        const max=w-Math.max(left,44)-type.length*7.7-23;
        text(col.name+(col.nullable?' ?':''),x+Math.max(left,44),cy,'14px Arial','text','left',Math.max(20,max));
        if(type) text(type,x+w-14,cy,'12px monospace','secondary','right');
      });
    }
    out.toBlob(blob=>blob?download(blob,'schema.png'):toast('Could not export image.'),'image/png');
  }

  $('export').onclick=()=>{
    $('formats').hidden=!$('formats').hidden;
    $('export').setAttribute('aria-expanded',String(!$('formats').hidden));
  };
  $('formats').onclick=ev=>{
    if(ev.target.dataset.format==='png') exportPng();
    if(ev.target.dataset.format==='json') download(new Blob([JSON.stringify(schema,null,2)],{type:'application/json'}),'schema.json');
    $('formats').hidden=true;$('export').setAttribute('aria-expanded','false');
  };
  document.addEventListener('click',ev=>{
    if(!ev.target.closest('.export')) {$('formats').hidden=true;$('export').setAttribute('aria-expanded','false');}
  });
  $('toggle').onclick=()=>showSide($('side').hidden);
  $('close').onclick=()=>showSide(false);
  $('tables').onclick=()=>tab(false);
  $('details').onclick=()=>{
    if(selected) inspect(selected);
    else {
      $('info').replaceChildren();
      drawText('p','Select a table to inspect its columns and relationships.','muted',$('info'));
      tab(true);
    }
  };
  $('warnings').onclick=()=>{
    $('info').replaceChildren();
    drawText('h1','Scan warnings','',$('info'));
    for (const warning of warnings) drawText('p',warning,'',$('info'));
    tab(true);
  };
  $('layout').onclick=()=>{focus=null;update();arrange();};
  $('search').oninput=list;
  $('types').onchange=()=>world.classList.toggle('no-types',!$('types').checked);
  $('foreign').onchange=$('eloquent').onchange=update;
  $('plus').onclick=()=>zoom(z*1.2);
  $('minus').onclick=()=>zoom(z/1.2);
  $('fit').onclick=fit;
  $('theme').onclick=()=>{
    document.documentElement.classList.toggle('dark');
    render();
  };
  $('clear').onclick=()=>{focus=null;update();fit();if(selected)inspect(selected);};
  viewport.addEventListener('wheel',ev=>{
    ev.preventDefault();
    const rect=viewport.getBoundingClientRect();
    zoom(z*Math.exp(-clamp(ev.deltaY,-90,90)*.003),ev.clientX-rect.left,ev.clientY-rect.top);
  },{passive:false});
  const pointers=new Map();
  let drag=null,pinch=null;
  const position=ev=>({x:ev.clientX,y:ev.clientY});
  function distance() {
    const [a,b]=[...pointers.values()];
    return {d:Math.hypot(a.x-b.x,a.y-b.y),x:(a.x+b.x)/2,y:(a.y+b.y)/2};
  }
  viewport.addEventListener('pointerdown',ev=>{
    if (ev.button!==0 || ev.target.closest('button')) return;
    viewport.setPointerCapture(ev.pointerId);
    pointers.set(ev.pointerId,position(ev));
    if(pointers.size===2) {pinch=distance();drag=null;return;}
    if(pointers.size>2) return;
    const card=ev.target.closest('.card');
    const n=card?nodes.get(card.dataset.table):null;
    drag={n,px:ev.clientX,py:ev.clientY,x:n?n.x:x,y:n?n.y:y,moved:false};
  });
  viewport.addEventListener('pointermove',ev=>{
    if(!pointers.has(ev.pointerId)) return;
    pointers.set(ev.pointerId,position(ev));
    if(pinch&&pointers.size>=2) {
      const next=distance();
      x+=next.x-pinch.x;y+=next.y-pinch.y;
      if(pinch.d>0) zoom(z*next.d/pinch.d,next.x,next.y-viewport.getBoundingClientRect().top);
      pinch=next;return;
    }
    if(!drag) return;
    const dx=ev.clientX-drag.px,dy=ev.clientY-drag.py;
    if(!drag.moved&&Math.hypot(dx,dy)<4) return;
    drag.moved=true;
    viewport.classList.add('dragging');
    if(drag.n) {drag.n.x=drag.x+dx/z;drag.n.y=drag.y+dy/z;}
    else {x=drag.x+dx;y=drag.y+dy;}
    render();
  });
  function end(ev) {
    if(!pointers.delete(ev.pointerId)) return;
    if(drag&&!drag.moved&&ev.type==='pointerup') {
      if(drag.n) inspect(drag.n,mobile.matches && z<.72);
      else {selected=null;list();render();if(mobile.matches)showSide(false);else tab(false);}
    }
    drag=null;pinch=null;viewport.classList.remove('dragging');
  }
  viewport.addEventListener('pointerup',end);
  viewport.addEventListener('pointercancel',end);
  viewport.addEventListener('lostpointercapture',end);
  document.addEventListener('keydown',ev=>{
    if(ev.key==='Escape') {
      $('formats').hidden=true;$('export').setAttribute('aria-expanded','false');
      if(mobile.matches) showSide(false);
      else {selected=null;tab(false);list();render();}
    }
    if(ev.target.matches('input')||ev.altKey||ev.ctrlKey||ev.metaKey) return;
    if(ev.key==='+'||ev.key==='=') zoom(z*1.2);
    if(ev.key==='-') zoom(z/1.2);
    if(ev.key==='0') fit();
    if(ev.key==='/'&&!ev.target.matches('button')) {ev.preventDefault();tab(false);$('search').focus();}
  });
  mobile.addEventListener('change',()=>{showSide(!mobile.matches);fit();});
  showSide(!mobile.matches);
  update();arrange();
  new ResizeObserver(()=>fit()).observe(viewport);
})();
