{{-- Enrolment steps: 1 details, 2 tea roster, 3 review and pay. $current = 1|2|3 --}}
<nav aria-label="Enrolment steps" class="mb-4">
    <ol class="list-unstyled d-flex flex-wrap gap-2 mb-0">
        @foreach ([1 => 'Your details', 2 => 'Tea roster', 3 => 'Review and pay'] as $n => $label)
            <li class="badge rounded-pill fs-6 fw-normal {{ $n === $current ? 'text-bg-primary' : ($n < $current ? 'text-bg-success' : 'text-bg-light border') }}"
                @if ($n === $current) aria-current="step" @endif>
                {{ $n }}. {{ $label }}
            </li>
        @endforeach
    </ol>
</nav>
