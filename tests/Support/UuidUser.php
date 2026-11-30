<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Tests\Support;

use DanielCristea\SimpleSurveys\Concerns\HasSurveyResponses;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;

final class UuidUser extends Authenticatable
{
    use HasSurveyResponses;
    use HasUuids;

    protected $table = 'uuid_users';

    /** @var list<string> */
    protected $guarded = [];
}
