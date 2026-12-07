@extends('mailer::layouts.app')

@section('content')
<div class="container">

    <div class="section">

        <div class="form-inline mb-3">
            <label class="mr-2 mb-0" for="chart-range">Date range</label>
            <input type="text" id="chart-range" class="form-control mailer-range" autocomplete="off">
        </div>

        <canvas id="newsletter-statistics-chart" width="400" height="120"></canvas>

        <h2 class="mt-6">
            Newsletters

            <a href="{{ route('mailer.newsletters.create') }}" class="btn btn-primary text-white">
                Create
            </a>
        </h2>

        <form method="GET" class="js-range-form form-inline mb-3">
            @foreach (['sort', 'dir', 'from', 'to', 'per_page'] as $param)
                @if (request($param) !== null)
                    <input type="hidden" name="{{ $param }}" value="{{ request($param) }}">
                @endif
            @endforeach

            @foreach ($availableFilters as $key => $options)
                <div class="form-group mr-3 mb-2">
                    <label class="mr-2 mb-0" for="filter-{{ $key }}">{{ ucfirst($key) }}</label>
                    <select id="filter-{{ $key }}" name="{{ $key }}" class="custom-select js-auto-submit">
                        <option value="">-</option>
                        @foreach ($options as $value => $label)
                            <option value="{{ $value }}" @selected($filters[$key] === (string) $value)>
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>
                </div>
            @endforeach

            <noscript><button type="submit" class="btn btn-primary mb-2">Filter</button></noscript>
        </form>

        <div class="js-pagination">{{ $newsletters->links() }}</div>

        <table class="table">
            <thead>
                <tr>
                    <th>@include('mailer::newsletters._sortable_header', ['column' => 'id', 'label' => '#'])</th>
                    <th>@include('mailer::newsletters._sortable_header', ['column' => 'segment', 'label' => 'Segment'])</th>
                    <th>@include('mailer::newsletters._sortable_header', ['column' => 'event', 'label' => 'Event'])</th>
                    <th>@include('mailer::newsletters._sortable_header', ['column' => 'action', 'label' => 'Action'])</th>
                    <th>@include('mailer::newsletters._sortable_header', ['column' => 'category', 'label' => 'Category'])</th>
                    <th>@include('mailer::newsletters._sortable_header', ['column' => 'subject', 'label' => 'Subject'])</th>
                    <th>@include('mailer::newsletters._sortable_header', ['column' => 'scheduled', 'label' => 'Scheduled'])</th>
                    <th>@include('mailer::newsletters._sortable_header', ['column' => 'rate', 'label' => 'Rate'])</th>
                    <th>@include('mailer::newsletters._sortable_header', ['column' => 'status', 'label' => 'Status'])</th>
                    <th>Sent</th>
                    <th>Clicks</th>
                    <th>Unsubscribes</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($newsletters as $newsletter)
                    <tr data-newsletter-id="{{ $newsletter->id }}">
                        <th scope="row">{{ $newsletter->id }}</th>
                        <td>{{ $newsletter->segment ?? '-' }}</td>
                        <td>{{ $newsletter->event ?? '-' }}</td>
                        <td>{{ $newsletter->action ?? '-' }}</td>
                        <td>{{ $newsletter->category ?? '-' }}</td>
                        <td>{{ $newsletter->subject }}</td>
                        <td>{{ $newsletter->after }}</td>
                        <td>{{ $newsletter->daily_rate }}</td>
                        <td>{{ $newsletter->is_active ? 'Active' : 'Inactive' }}</td>
                        <td class="js-sent">…</td>
                        <td class="js-clicked">…</td>
                        <td class="js-unsubscribe">…</td>
                        <td>
                            <a href="{{ route('mailer.newsletters.show', $newsletter) }}" class="btn btn-info text-white">
                                View
                            </a>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="d-flex justify-content-between align-items-center">
            <div class="js-pagination">{{ $newsletters->links() }}</div>

            <form method="GET" class="js-range-form form-inline">
                @foreach (['sort', 'dir', 'from', 'to'] as $param)
                    @if (request($param) !== null)
                        <input type="hidden" name="{{ $param }}" value="{{ request($param) }}">
                    @endif
                @endforeach

                <div class="form-group">
                    <label class="mr-2 mb-0" for="per_page">Per page</label>
                    <select id="per_page" name="per_page" class="custom-select js-auto-submit">
                        @foreach ($perPageOptions as $option)
                            <option value="{{ $option }}" @selected($perPage === $option)>{{ $option }}</option>
                        @endforeach
                    </select>
                </div>
            </form>
        </div>

    </div>

</div>
@endsection

@push('styles')
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css" integrity="sha384-RkASv+6KfBMW9eknReJIJ6b3UnjKOKC5bOUaNgIY778NFbQ8MtWq9Lr/khUgqtTt" crossorigin="anonymous">
<style nonce="{{ Vite::cspNonce() }}">
.mailer-range { max-width: 240px; }
</style>
@endpush

@push('scripts')
    @include('mailer::newsletters._statistics', ['endpoint' => route('mailer.newsletters.statistics.index')])

    <script nonce="{{ Vite::cspNonce() }}">
        document.querySelectorAll('.js-auto-submit').forEach(function (select) {
            select.addEventListener('change', function () {
                select.form.submit();
            });
        });
    </script>
@endpush
