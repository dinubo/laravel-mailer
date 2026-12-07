<?php

namespace Dinubo\Mailer\Http\Controllers;

use Illuminate\Routing\Controller;
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Models\Message;

class UnsubscribeController extends Controller
{
    public function show($refId)
    {
        $message = Message::where('uuid', Mailer::toUuid($refId))->firstOrFail();

        return view($message->contact->unsubscribe_at ? 'mailer::unsubscribe' : 'mailer::unsubscribe-confirm', compact('message'));
    }

    public function store($refId)
    {
        $message = Message::where('uuid', Mailer::toUuid($refId))->firstOrFail();

        $message->unsubscribe();

        return view('mailer::unsubscribe', compact('message'));
    }
}
