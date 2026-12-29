@php($region = \App\Support\Region::class)
@if ($only = $region::only())
    {{-- Each region has its own server and database: link to the other panel --}}
    <span class="me-3 text-sm text-gray-600 dark:text-gray-300">
        {{ $region::SITES[$only] }}
        @if (config('regions.other_admin_url') && $region::isSuperAdmin())
            · <a class="underline" href="{{ config('regions.other_admin_url') }}">Open the other region</a>
        @endif
    </span>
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
