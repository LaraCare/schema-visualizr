<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use LaraCare\SchemaVisualizr\Services\Analyzer;
use LaraCare\SchemaVisualizr\Services\Renderer;

require __DIR__.'/../vendor/autoload.php';

function expect(bool $ok, string $description): void
{
    if (! $ok) {
        throw new RuntimeException($description);
    }
}

function named(array $items): array
{
    return array_column($items, null, 'name');
}

$analyzer = new Analyzer;
$renderer = new Renderer;
$fixtures = __DIR__.'/fixtures';
$example = $analyzer->analyze([$fixtures.'/migrations'], [$fixtures.'/Models']);
$tables = named($example['tables']);
expect(! $example['warnings'], 'Clean fixture scan');
expect(count($tables) === 6 && array_sum(array_map(fn ($t) => count($t['columns']), $tables)) === 37, 'Tables and columns');
expect(count($example['edges']) === 5, 'Deduplicated links');
foreach ($example['edges'] as $edge) {
    expect($edge['kind'] === 'foreign' && count($edge['relations']) === 2, 'FK with inverse methods');
    expect($edge['cardinality'] === ($edge['from'] === 'payments' ? '1:1' : 'N:1'), 'Unique FK');
}
$orders = named($tables['orders']['columns']);
expect($orders['total']['type'] === 'decimal(12, 2)' && $orders['status']['values'] === ['pending', 'paid', 'shipped'], 'Types');
expect(! isset($orders['computed_value']) && $orders['user_id']['foreign'], 'Do not treat fillable as columns');
expect(array_keys($orders) === ['id', 'user_id', 'number', 'status', 'total', 'placed_at', 'created_at', 'updated_at'], 'After ordering');
expect(isset(named($tables['users']['columns'])['email_verified_at']), 'Rename and ignore down()');
expect($renderer->render($example, 'json') === $renderer->render($analyzer->analyze([$fixtures.'/migrations'], [$fixtures.'/Models']), 'json'), 'Stable results');
expect(! str_contains($renderer->render($example, 'html', '</script><script>bad()</script>'), '</script><script>bad()'), 'Script-safe encoding');
expect(str_starts_with($renderer->render($example, 'mermaid'), 'erDiagram'), 'Mermaid format');
$excluded = $analyzer->analyze([$fixtures.'/migrations'], [$fixtures.'/Models'], ['payments']);
expect(count($excluded['tables']) === 5 && count($excluded['edges']) === 4, 'Exclusion');
$dir = sys_get_temp_dir().'/visualizr-'.bin2hex(random_bytes(8));
mkdir($dir.'/m', 0700, true);
mkdir($dir.'/classes');
try {
    file_put_contents($dir.'/classes/accounts.php', <<<'MODEL'
<?php
namespace App\Domain;
use Illuminate\Database\Eloquent\Model as ParentModel;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Foundation\Auth\User as Authenticatable;
file_put_contents(__DIR__.'/executed', 'bad');
abstract class Base extends ParentModel {
    use HasUlids;
    protected $primaryKey = 'code';
}
class Owner extends Base {
    protected $table = 'accounts';
    public function invoices() { return $this->hasMany(Invoice::class, 'owner_code')->latest(); }
    public function tags() { return $this->belongsToMany(Tag::class, 'tag_map', 'account_code', 'tag_id'); }
    public function notes() { return $this->morphMany(Note::class, 'subject'); }
}
class Invoice extends ParentModel {
    protected $table = 'bills';
    public function owner() { return $this->belongsTo(Owner::class, 'owner_code', 'code'); }
    public function reviewer() { return $this->belongsTo(AuthenticUser::class, 'reviewed_by'); }
    public function parent() { return $this->belongsTo(self::class, 'parent_id'); }
}
class AuthenticUser extends Authenticatable {
    protected $table = 'staff';
}
class Note extends ParentModel {
    public function subject() { return $this->morphTo(); }
}
class Tag extends ParentModel {}
class Worker {}
MODEL);
    file_put_contents($dir.'/m/01_schema.php', <<<'MIGRATION'
<?php
use App\Domain\Owner as Customer;
use Illuminate\Support\Facades\Schema as S;
return new class {
    public function up() {
        $unused = file_put_contents(__DIR__.'/executed', 'bad');
        S::create('accounts', function ($b) {
            $b->ulid('code')->primary();
            $b->string('label');
            $b->unique(['code', 'label']);
        });
        S::create('staff', fn ($t) => $t->id());
        S::create('tags', fn ($t) => $t->id());
        S::create('tag_map', function ($t) {
            $t->foreignUlid('account_code')->references('code')->on('accounts');
            $t->foreignId('tag_id')->constrained();
            $t->primary(['account_code', 'tag_id']);
        });
        S::create('notes', function ($t) {
            $t->id();
            $t->nullableUlidMorphs('subject');
            $t->softDeletesTz();
            $t->rememberToken();
        });
        S::create('invoices', function ($b) {
            $b->id();
            $b->foreignIdFor(Customer::class)->nullable()->constrained()->nullOnDelete();
            $b->foreignId('reviewed_by')->nullable();
            $b->foreignId('parent_id')->nullable()->constrained('invoices');
            $b->string('obsolete');
            $b->string('comment', 50)->nullable();
            $b->foreignId('old_id')->constrained('staff');
            $b->unsignedBigInteger('other_id');
            $b->foreign('other_id')->references('id')->on('staff');
            $b->timestampsTz(3);
        });
        S::create('audit', function ($t) {
            $t->ulid('code');
            $t->string('label');
            $t->foreign(['code','label'])->references(['code','label'])->on('accounts')->cascadeOnUpdate();
            $t->uuid('external_id')->unique();
            $t->jsonb('payload');
        });
        S::create('trash', fn ($t) => $t->id());
    }
    public function down() { S::drop('accounts'); }
};
MIGRATION);
    file_put_contents($dir.'/m/02_change.php', <<<'MIGRATION'
<?php
use Illuminate\Support\Facades\Schema;
class Modify {
    public function up() {
        Schema::dropIfExists('trash');
        Schema::rename('invoices', 'bills');
        Schema::table('bills', function ($table) {
            $table->dropColumn('obsolete');
            $table->dropConstrainedForeignId('old_id');
            $table->dropForeign(['other_id']);
            $table->string('comment', 180)->change();
            $table->decimal(column: 'amount', total: 10, places: 3);
        });
        Schema::table('accounts', fn ($t) => $t->renameColumn('label', 'title'));
    }
}
MIGRATION);
    $result = $analyzer->analyze([$dir.'/m'], [$dir.'/classes'], [], 100, 'ulid');
    expect(! file_exists($dir.'/m/executed') && ! file_exists($dir.'/classes/executed'), 'No PHP execution');
    expect(! $result['warnings'], json_encode($result['warnings']));
    $t = named($result['tables']);
    expect(count($t) === 7 && ! isset($t['trash']) && ! isset($t['invoices']) && ! isset($t['workers']), 'Renames and drops');
    $bills = named($t['bills']['columns']);
    expect($bills['owner_code']['type'] === 'ulid' && $bills['owner_code']['nullable'], 'Inherited ULID and custom key');
    expect(! $bills['reviewed_by']['foreign'] && ! $bills['other_id']['foreign'], 'Do not invent foreign keys');
    expect(! isset($bills['obsolete'], $bills['old_id']) && ! $bills['comment']['nullable'] && $bills['comment']['type'] === 'string(180)', 'Modify and drop');
    expect($bills['amount']['type'] === 'decimal(10, 3)' && $bills['created_at']['type'] === 'timestampTz(3)', 'Precision');
    $notes = named($t['notes']['columns']);
    expect($notes['subject_id']['type'] === 'ulid' && $notes['subject_type']['nullable'] && $notes['remember_token']['type'] === 'string(100)', 'Special columns');
    expect($t['notes']['relations'][0]['to'] === null, 'Unbound polymorphic relation');
    $links = $result['edges'];
    expect(count($links) === 7, 'Pivot, FK, self, morph and inferred links');
    $find = fn ($from, $to) => array_values(array_filter($links, fn ($e) => $e['from'] === $from && $e['to'] === $to))[0];
    expect($find('audit', 'accounts')['references'] === ['code', 'title'] && $find('audit', 'accounts')['onUpdate'] === 'cascade', 'Composite FK and rename');
    expect($find('bills', 'bills')['kind'] === 'foreign' && count($find('bills', 'bills')['relations']) === 1, 'Self link');
    expect($find('bills', 'staff')['kind'] === 'eloquent', 'Model-only link');
    expect($find('bills', 'accounts')['onDelete'] === 'set null', 'FK action');
    expect($find('tag_map', 'tags')['relations'][0]['type'] === 'belongsToMany', 'Pivot association');
    expect(str_contains($renderer->render($result, 'mermaid'), '..'), 'Dashed model links');
    file_put_contents($dir.'/m/03_bad.php', '<?php class {');
    file_put_contents($dir.'/m/04_dynamic.php', '<?php class DynamicMigration { public function up() { Schema::create($post, function($t){}); DB::statement("DROP TABLE x"); } }');
    $partial = $analyzer->analyze([$dir.'/m'], [$dir.'/classes']);
    expect(count($partial['warnings']) === 3 && count($partial['tables']) === 7, 'Partial scan with diagnostics');
    echo "Schema analysis, safety, diagnostics and export tests passed.\n";
} finally {
    (new Filesystem)->deleteDirectory($dir);
}
