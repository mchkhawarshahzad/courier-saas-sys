@props(['shipment', 'statuses'])
<x-tag :tone="$shipment->category->tone()">{{ $statuses[$shipment->status]->label ?? $shipment->status }}</x-tag>
