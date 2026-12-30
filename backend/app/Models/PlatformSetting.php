<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One superadmin-controlled platform setting. Lives in the central database. */
class PlatformSetting extends Model
{
    protected $connection = 'mysql';

    protected $fillable = ['key', 'value', 'updated_by'];
}
