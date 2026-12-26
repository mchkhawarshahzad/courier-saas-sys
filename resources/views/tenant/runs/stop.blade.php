@php $title = $stop->place()['name']; $may = auth()->user()->hasPermission('dispatch.manage'); @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :text="__(\App\Modules\Dispatch\Models\RunStop::KINDS[$stop->kind]).', '.$stop->run->rider->user->name" :back="route('tenant.runs.show', $stop->run)" :back-label="$stop->run->number" />
    <div class="split"><div class="stack">@if ($may || ! $stop->isOpen())<x-stop-work :stop="$stop" :settings="$settings" :operation="$operation" />@else<div class="notice"><i class="bi bi-hourglass" aria-hidden="true"></i><p>{{ __('No result yet.') }}</p></div>@endif</div><div class="stack"><x-stop-place :stop="$stop" /></div></div>
</x-layouts.panel>
