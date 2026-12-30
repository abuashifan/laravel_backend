<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Hari libur nasional dan cuti bersama di database pusat, untuk menggeser tenggat pajak. */
class NationalHoliday extends Model
{
    protected $fillable = ['date', 'name', 'is_joint_leave', 'source'];

    protected $casts = ['date' => 'date:Y-m-d', 'is_joint_leave' => 'boolean'];
}
