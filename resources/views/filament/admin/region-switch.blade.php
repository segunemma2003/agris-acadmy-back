@php($region = \App\Support\Region::class)
@if ($region::only())
    @if ($region::isSuperAdmin())
        @include('filament.admin.region-menu')
    @else
        <span class="me-3 text-sm text-gray-600 dark:text-gray-300">{{ $region::SITES[$region::only()] }}</span>
    @endif
@elseif ($region::isSuperAdmin())
    <form method="POST" action="{{ route('admin.region') }}" class="me-3">
        @csrf
        <label class="sr-only" for="admin-region">Region shown</label>
        <select id="admin-region" name="region" onchange="this.form.submit()"
            class="rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900 dark:text-white">
            <option value="all" @selected(! $region::scope())>All regions</option>
            @foreach ($region::SITES as $key => $label)
                <option value="{{ $key }}" @selected($region::scope() === $key)>{{ $label }}</option>
            @endforeach
        </select>
    </form>
@elseif ($locked = $region::lockedTo())
    <span class="me-3 text-sm text-gray-600 dark:text-gray-300">{{ $region::SITES[$locked] ?? $locked }}</span>
@endif
