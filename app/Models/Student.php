<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Student extends Model
{
    protected $fillable = [
        'user_id',
        'school_id',
        'first_registered_term_id',
        'education_level',
        'sex',
        'religion',
        'dob',
        'address',
        'photo_path',
        'status',
        'exit_reason',
        'reactivation_requested_at',
        'reactivation_requested_by_user_id',
        'reactivation_approved_at',
        'reactivation_approved_by_user_id',
        'graduated_at',
        'graduation_session_id',
    ];

    protected $casts = [
        'graduated_at' => 'datetime',
        'reactivation_requested_at' => 'datetime',
        'reactivation_approved_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function school()
    {
        return $this->belongsTo(School::class);
    }
}
