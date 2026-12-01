<?php

namespace App\Enums;

enum MemberType: string
{
    case Student = 'student';
    case Faculty = 'faculty';
    case Staff = 'staff';
}
