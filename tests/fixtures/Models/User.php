<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    public function shouldNeverRun(): void
    {
        throw new \LogicException('Never execute model code');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}
