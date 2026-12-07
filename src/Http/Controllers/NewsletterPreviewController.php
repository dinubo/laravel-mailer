<?php

namespace Dinubo\Mailer\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Dinubo\Mailer\Models\Newsletter;

class NewsletterPreviewController extends Controller
{
    public function __invoke(Request $request, Newsletter $newsletter)
    {
        return $newsletter->preview($request->user())['html'];
    }
}
