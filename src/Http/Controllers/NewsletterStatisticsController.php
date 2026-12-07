<?php

namespace Dinubo\Mailer\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Dinubo\Mailer\Models\Newsletter;

class NewsletterStatisticsController extends Controller
{
    public function index(Request $request)
    {
        $range = $this->validateRange($request);

        $chart_data = Newsletter::statistics(null, $range['from'] ?? null, $range['to'] ?? null);

        return response()->json($chart_data);
    }

    public function show(Request $request, Newsletter $newsletter)
    {
        $range = $this->validateRange($request);

        $chart_data = $newsletter->getStatistics($range['from'] ?? null, $range['to'] ?? null);

        return response()->json($chart_data);
    }

    private function validateRange(Request $request): array
    {
        $validator = Validator::make($request->all(), [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator, response()->json(['errors' => $validator->errors()], 422));
        }

        return $validator->validated();
    }
}
