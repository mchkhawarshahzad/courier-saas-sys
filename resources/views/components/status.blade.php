@props(['shipment', 'statuses'])
<x-tag :tone="$shipment->category->tone()">{{ __($statuses[$shipment->status]->label ?? $shipment->status) }}</x-tag>
