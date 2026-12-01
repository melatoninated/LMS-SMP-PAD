<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ParentProfile extends Model
{
    protected $table = 'parents';
    protected $fillable = ['user_id', 'student_id', 'phone', 'address', 'is_deleted'];

    public function user() { return $this->belongsTo(User::class); }
    public function student() { return $this->belongsTo(Student::class); }
    public function students() { return $this->belongsToMany(Student::class, 'parent_student')->withPivot('relationship'); }
}
