<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Tests\Support;

use DanielCristea\SimpleSurveys\Concerns\HasSurveyResponses;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Foundation\Auth\User as Authenticatable;

final class UlidUser extends Authenticatable
{
    use HasSurveyResponses;
    use HasUlids;

    protected $table = 'ulid_users';

    /** @var list<string> */
    protected $guarded = [];
}
