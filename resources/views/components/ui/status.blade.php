@props(['active'])
<x-ui.badge :color="$active ? 'success' : 'danger'">{{ $active ? 'Active' : 'Inactive' }}</x-ui.badge>
