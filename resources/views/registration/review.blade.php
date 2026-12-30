@extends('layouts.app')

@section('title', 'Review and pay')

@section('content')
@include('registration.partials.steps', ['current' => 3])

<h1>Review and pay</h1>

<div class="card mb-3">
    <div class="card-body">
        <h2 class="h5 card-title">Children enrolling in {{ \App\Support\SchoolYear::current() }}</h2>
        <ul class="mb-2">
            @foreach ($parent->children as $child)
                <li>{{ $child->first_name }} {{ $child->last_name }}
                    (age {{ $child->ageAtApril() }} on {{ \App\Support\ChildAge::referenceLabel(\App\Support\SchoolYear::current()) }}, {{ $child->day_school_year }})</li>
            @endforeach
        </ul>
        <a href="{{ route('registration.update', $token) }}">Change your details</a>
    </div>
</div>

@if ($rosterStep)
    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h5 card-title">Tea roster</h2>
            @if ($note)
                <p class="mb-2">None of the dates work for you. The tea-roster team will be in touch.</p>
            @elseif ($yesDates->isNotEmpty())
                <p class="mb-1">You can help on:</p>
                <ul class="mb-2">
                    @foreach ($yesDates as $answer)
                        <li>{{ $answer->roster_date->format('l j F Y') }}</li>
                    @endforeach
                </ul>
                <p class="small text-muted">You will only be rostered on one of these. We will email you when it is confirmed.</p>
            @else
                <p class="mb-2">You have not chosen any dates yet.</p>
            @endif
            <a href="{{ route('enrol.tea_roster', $token) }}">Change your tea-roster dates</a>
        </div>
    </div>
@endif

<form method="POST" action="{{ route('enrol.pay', $token) }}">
    @csrf
    <p class="fs-5">Amount to pay: <strong>${{ number_format($amount, 2) }}</strong></p>
    <button type="submit" class="btn btn-success btn-lg">Pay securely with Stripe</button>
</form>
@endsection
