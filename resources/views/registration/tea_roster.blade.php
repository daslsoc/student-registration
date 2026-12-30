@extends('layouts.app')

@section('title', 'Tea roster')

@section('content')
@include('registration.partials.steps', ['current' => 2])

<h1>Tea roster</h1>

<p>Each family helps with the Saturday tea once a year. Tell us which of these
Saturdays you could help on. <strong>You will only be rostered on one of them</strong>,
and we will email you when it is confirmed.</p>

<p>Please answer every date, and choose at least <strong>{{ $minimum }}</strong>
{{ \Illuminate\Support\Str::plural('date', $minimum) }} you can help on.</p>

@if ($errors->any())
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ route('enrol.tea_roster.save', $token) }}" id="tea-roster-form">
    @csrf

    <div class="mb-3">
        <button type="button" class="btn btn-outline-primary btn-sm" data-answer-all="yes">I can help on all of them</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-answer-all="clear">Clear</button>
    </div>

    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th scope="col">Saturday</th>
                    <th scope="col">Term</th>
                    <th scope="col">Can you help?</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($dates as $date)
                    @php
                        $key = $date['date'];
                        $current = old('answers.'.$key, $answers[$key] ?? null);
                        $label = \Illuminate\Support\Carbon::parse($key)->format('l j F Y');
                    @endphp
                    <tr>
                        <th scope="row" class="fw-normal">{{ $label }}</th>
                        <td>{{ $date['term'] ? 'Term '.$date['term'] : '' }}</td>
                        <td>
                            @if ($date['open'])
                                <div class="btn-group" role="radiogroup" aria-label="Can you help on {{ $label }}?">
                                    <input type="radio" class="btn-check" name="answers[{{ $key }}]" id="yes-{{ $key }}" value="yes" @checked($current === 'yes')>
                                    <label class="btn btn-outline-success" for="yes-{{ $key }}">Yes</label>
                                    <input type="radio" class="btn-check" name="answers[{{ $key }}]" id="no-{{ $key }}" value="no" @checked($current === 'no')>
                                    <label class="btn btn-outline-secondary" for="no-{{ $key }}">No</label>
                                </div>
                            @else
                                <span class="text-muted">Full</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="card mb-4">
        <div class="card-body">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="none_work" value="1" id="none_work"
                       @checked(old('none_work', $note !== null))>
                <label class="form-check-label" for="none_work">None of these dates work for us</label>
            </div>
            <div class="mt-2">
                <label for="note" class="form-label">Please tell us why, so the tea-roster team can help</label>
                <textarea class="form-control" name="note" id="note" rows="2" maxlength="500">{{ old('note', $note) }}</textarea>
            </div>
        </div>
    </div>

    <a href="{{ route('registration.update', $token) }}" class="btn btn-link">Back to your details</a>
    <button type="submit" class="btn btn-primary">Continue</button>
</form>
@endsection
