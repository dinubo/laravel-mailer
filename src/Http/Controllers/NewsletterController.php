<?php

namespace Dinubo\Mailer\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Dinubo\Mailer\Http\Requests\NewsletterRequest;
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Models\Newsletter;

class NewsletterController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $sortable = [
            'id' => 'id',
            'segment' => 'segment',
            'event' => 'event',
            'action' => 'action',
            'category' => 'category',
            'subject' => 'subject',
            'scheduled' => 'after_sec',
            'rate' => 'daily_rate',
            'status' => 'is_active',
        ];

        $availableFilters = [
            'status' => ['active' => 'Active', 'inactive' => 'Inactive'],
            'segment' => $this->options('segment', Mailer::getSegments()->pluck('name', 'value')->all()),
            'event' => $this->options('event', Mailer::getEvents()->pluck('name', 'value')->all()),
            'category' => $this->options('category'),
        ];

        $perPageOptions = [10, 25, 50, 100, 500];

        $validator = Validator::make($request->all(), [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'sort' => ['nullable', Rule::in(array_keys($sortable))],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', Rule::in($perPageOptions)],
            'status' => ['nullable', Rule::in(array_keys($availableFilters['status']))],
            'segment' => ['nullable', Rule::in(array_keys($availableFilters['segment']))],
            'event' => ['nullable', Rule::in(array_keys($availableFilters['event']))],
            'category' => ['nullable', Rule::in(array_keys($availableFilters['category']))],
        ]);

        abort_if($validator->fails(), 422, $validator->errors()->first());

        $sort = $this->preference($request, 'sort', array_keys($sortable)) ?? 'category';
        $dir = $this->preference($request, 'dir', ['asc', 'desc']) ?? 'asc';
        $perPage = (int) ($this->preference($request, 'per_page', array_map('strval', $perPageOptions)) ?? 25);

        $filters = [];
        foreach ($availableFilters as $key => $options) {
            $filters[$key] = $this->preference($request, $key, array_keys($options));
        }

        $newsletters = Newsletter::query()
            ->when($filters['status'], function ($query) use ($filters) {
                $query->where('is_active', $filters['status'] === 'active');
            })
            ->when($filters['segment'], function ($query) use ($filters) {
                $query->where('segment', $filters['segment']);
            })
            ->when($filters['event'], function ($query) use ($filters) {
                $query->where('event', $filters['event']);
            })
            ->when($filters['category'], function ($query) use ($filters) {
                $query->where('category', $filters['category']);
            })
            ->orderBy($sortable[$sort], $dir)
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        return view('mailer::newsletters.index', compact('newsletters', 'sort', 'dir', 'perPage', 'perPageOptions', 'availableFilters', 'filters'));
    }

    /**
     * @param list<string> $allowed
     */
    private function preference(Request $request, string $param, array $allowed): ?string
    {
        if ($request->has($param)) {
            $value = $request->query($param);
            session(["mailer.$param" => $value]);

            return $value;
        }

        $value = session("mailer.$param");

        return in_array($value, $allowed, true) ? $value : null;
    }

    /**
     * @param array<string, string> $labels
     * @return array<string, string> distinct column values mapped to display labels
     */
    private function options(string $column, array $labels = []): array
    {
        return Newsletter::query()
            ->whereNotNull($column)
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->mapWithKeys(fn ($value) => [$value => $labels[$value] ?? $value])
            ->all();
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $newsletter = null;

        if (request()->has('from')) {
            $newsletter = Newsletter::find(request()->from);
        }

        if (!$newsletter) {
            $newsletter = new Newsletter();
        }

        $newsletter->is_active = false;

        $placeholders = Mailer::getPlaceholders();

        $segments = Mailer::getSegments();

        $events = Mailer::getEvents();

        $actions = Mailer::getActions();

        return view('mailer::newsletters.create', compact('newsletter', 'placeholders', 'segments', 'events', 'actions'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(NewsletterRequest $request)
    {
        $newsletter = new Newsletter($request->validated());

        $newsletter->save();

        return redirect()->route('mailer.newsletters.show', $newsletter);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Newsletter $newsletter)
    {
        $validator = Validator::make($request->all(), [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        abort_if($validator->fails(), 422, $validator->errors()->first());

        $subject = rescue(fn () => $newsletter->preview($request->user())['subject']);

        return view('mailer::newsletters.show', compact('newsletter', 'subject'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Newsletter $newsletter)
    {
        $for_deletion = request()->exists('delete');

        $placeholders = Mailer::getPlaceholders();

        $segments = Mailer::getSegments();

        $events = Mailer::getEvents();

        $actions = Mailer::getActions();

        return view('mailer::newsletters.edit', compact('newsletter', 'for_deletion', 'placeholders', 'segments', 'events', 'actions'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(NewsletterRequest $request, Newsletter $newsletter)
    {
        $newsletter->fill($request->validated());

        $newsletter->save();

        return redirect()->route('mailer.newsletters.show', $newsletter);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Newsletter $newsletter)
    {
        $newsletter->delete();

        return redirect()->route('mailer.newsletters.index');
    }
}
