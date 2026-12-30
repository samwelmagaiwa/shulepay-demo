<?php

namespace App\Observers;

use App\Models\School;
use App\Models\Subscription;

class SchoolObserver
{
    public function deleting(School $school): void
    {
        Subscription::where('school_id', $school->id)->delete();
    }
}
