<?php

namespace Dinubo\Mailer\Tests\Fixtures;

use Illuminate\Database\Eloquent\SoftDeletes;

class SoftDeletingRecipient extends Recipient
{
    use SoftDeletes;
}
