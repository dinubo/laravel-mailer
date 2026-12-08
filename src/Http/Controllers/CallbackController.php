<?php

namespace Dinubo\Mailer\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Dinubo\Mailer\Models\Message;

class CallbackController extends Controller
{
    public function postmark(Request $request)
    {
        switch ($request->RecordType) {
            case 'Bounce':
                $message = $this->message($request->input('MessageID'));

                if ($message && $request->Type === 'Unsubscribe' && ! $request->boolean('Inactive')) {
                    $message->unsubscribe(offline: true);
                } elseif ($message) {
                    $message->bounce(hard: $request->boolean('Inactive'));
                }

                break;

            case 'SpamComplaint':
                $message = $this->message($request->input('MessageID'));
                $message && $message->spam();

                break;
        }

        return response()->json(['message' => 'OK']);
    }

    public function resend(Request $request)
    {
        switch ($request->type) {
            case 'email.bounced':
                $message = $this->message($request->input('data.email_id'));
                $message && $message->bounce(hard: $request->input('data.bounce.type') === 'Permanent');

                break;

            case 'email.complained':
                $message = $this->message($request->input('data.email_id'));
                $message && $message->spam();

                break;
        }

        return response()->json(['message' => 'OK']);
    }

    protected function message(mixed $id): ?Message
    {
        return is_string($id) && $id !== '' ? Message::where('message_id', $id)->first() : null;
    }
}
