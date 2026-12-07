<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BowAssistance extends Model
{
    protected $table = 'bow_tbl_assistance_types';
    protected $primaryKey = 'assistance_id';
    protected $fillable = ['assistance_name', 'status'];
}
