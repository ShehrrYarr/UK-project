@props(['status'])
<x-ui.badge :color="['pending' => 'warning', 'dispatched' => 'info', 'received' => 'success', 'rejected' => 'danger'][$status->value]">{{ ucfirst($status->value) }}</x-ui.badge>
