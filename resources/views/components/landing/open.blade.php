@props(['role', 'label'])
{{-- Logs the visitor in with one click, in a new tab so this page stays open. --}}
<form method="POST" action="{{ route('demo.login', ['role' => $role]) }}" target="_blank">
    @csrf
    <button type="submit" class="btn dark small">{{ $label }}</button>
</form>
