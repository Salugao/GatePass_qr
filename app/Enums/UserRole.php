<?php

namespace App\Enums;

enum UserRole: string
{
    case Admin = 'administrator';
    case Security = 'security';
    case Lab = 'laboratory';
    case Office = 'office';
    case Student = 'student';
    case Faculty = 'faculty';
    case Staff = 'staff';
    case Visitor = 'visitor';
}
