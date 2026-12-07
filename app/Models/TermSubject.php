<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TermSubject extends Model
{
  protected $fillable = [
    'school_id',
    'class_id',
    'term_id',
    'subject_id',
    'teacher_user_id',
    'is_active',
    'retired_at',
    'retired_by_user_id',
  ];

  protected $casts = [
    'is_active' => 'boolean',
    'retired_at' => 'datetime',
  ];
}
