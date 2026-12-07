<?php

namespace Dinubo\Mailer\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Mail;
use Dinubo\Mailer\Mail\Newsletter as MailNewsletter;
use Dinubo\Mailer\Models\Newsletter;

class NewsletterSendController extends Controller
{
    public function __invoke(Request $request, Newsletter $newsletter)
    {
        $user = $request->user();

        $message = $newsletter->message($user);

        $message->save();

        Mail::sendNow(new MailNewsletter($message, $newsletter->samplePlaceholders($user)));

        return redirect()->route('mailer.newsletters.show', $newsletter);
    }
}
