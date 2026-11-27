<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;

class TaskDependency extends BaseModel
{
    use BelongsToOrganization;

    protected $table = 'task_dependencies';
}
