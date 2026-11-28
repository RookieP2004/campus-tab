<?php

use App\Modules\Events\Models\SchoolEvent;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\Ptm\Models\PtmMeeting;
use App\Modules\Timetable\Models\Timetable;

return [

    // Days a record stays in the recycle bin before the Chief may purge it.
    'purge_after_days' => 30,

    /*
    | Soft-deleted models listed in the recycle bin, by type name. Later
    | phases add students, staff records and the rest.
    */
    'recyclable' => [
        'user' => User::class,
        'student' => Student::class,
        'staff' => Staff::class,
        'timetable' => Timetable::class,
        'school_event' => SchoolEvent::class,
        'ptm_meeting' => PtmMeeting::class,
    ],

];
