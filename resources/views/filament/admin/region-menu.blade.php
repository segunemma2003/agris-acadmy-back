{{-- Each region has its own database, on the same address: choosing one opens its panel --}}
@php($only = \App\Support\Region::only())
<label class="sr-only" for="panel-region">Region</label>
<select id="panel-region" autocomplete="off" onchange="location.href = @js('/' . filament()->getCurrentPanel()->getPath() . '?region=') + this.value"
    class="me-3 rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900 dark:text-white">
    @foreach (\App\Support\Region::SITES as $key => $label)
        <option value="{{ $key }}" @selected($key === $only)>{{ $label }}</option>
    @endforeach
</select>
