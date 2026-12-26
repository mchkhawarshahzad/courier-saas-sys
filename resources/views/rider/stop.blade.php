<x-layouts.rider :title="$stop->place()['name']">
    <x-page-head :title="__(\App\Modules\Dispatch\Models\RunStop::KINDS[$stop->kind])" :back="route('tenant.rider.runs.show', $stop->run)" :back-label="__('Stops')" />
    <div class="stack"><x-stop-place :stop="$stop" /><x-stop-work :stop="$stop" :settings="$settings" :operation="$operation" door /></div>
</x-layouts.rider>
