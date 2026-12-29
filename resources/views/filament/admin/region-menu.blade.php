{{-- Each region has its own database, on the same address. Choosing one opens its panel,
     or with $stay the same page there (create forms). --}}
@php($only = \App\Support\Region::only())
@php($stay ??= false)
@php($id = $stay ? 'save-region' : 'panel-region')
<label class="{{ $stay ? 'text-sm font-semibold' : 'sr-only' }}" for="{{ $id }}">{{ $stay ? 'Save in' : 'Region' }}</label>
<select id="{{ $id }}" autocomplete="off"
    onchange="location.href = {{ $stay ? 'location.pathname' : \Illuminate\Support\Js::from('/' . filament()->getCurrentPanel()->getPath()) }} + '?region=' + this.value"
    class="me-3 rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900 dark:text-white">
    @foreach (\App\Support\Region::SITES as $key => $label)
        <option value="{{ $key }}" @selected($key === $only)>{{ $label }}</option>
    @endforeach
</select>
