@php($region = \App\Support\Region::class)
@if ($only = $region::only())
    {{-- Each region has its own database and panel: choosing the other one opens it --}}
    @if (config('regions.other_admin_url') && $region::isSuperAdmin())
        <label class="sr-only" for="admin-region">Region</label>
        <select id="admin-region" onchange="const url = this.value; this.selectedIndex = [...this.options].findIndex(o => o.defaultSelected); if (url) location.href = url"
            class="me-3 rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900 dark:text-white">
            @foreach ($region::SITES as $key => $label)
                <option value="{{ $key === $only ? '' : config('regions.other_admin_url') }}" @selected($key === $only)>{{ $label }}</option>
            @endforeach
        </select>
    @else
        <span class="me-3 text-sm text-gray-600 dark:text-gray-300">{{ $region::SITES[$only] }}</span>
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
