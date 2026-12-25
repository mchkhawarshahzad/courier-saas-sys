{{-- What is recorded when a parcel is given to somebody for good: at a door, at the counter, or back to the sender. --}}
@props(['shipment', 'settings', 'operation', 'back' => false, 'door' => false])
@php
    $proofs = \App\Modules\Dispatch\Models\ProofOfDelivery::RELATIONS; $due = $back ? \App\Core\Money\Money::zero($shipment->currency) : $shipment->dueOnDelivery();
    $here = $shipment->pieces->filter(fn ($p) => $p->holder_type !== 'lost'); $name = $back ? $shipment->sender_name : $shipment->receiver_name;
@endphp
<input type="hidden" name="operation_id" value="{{ $operation }}"><input type="hidden" name="latitude" data-latitude><input type="hidden" name="longitude" data-longitude>
@unless ($due->isZero())<div class="notice warn mb-3"><i class="bi bi-cash-coin" aria-hidden="true"></i><p>{{ __('Collect') }} <strong class="num"><bdi>{{ $due->format() }}</bdi></strong></p></div>@endunless
<div class="row g-3"><div class="col-sm-7"><x-field name="recipient" label="Handed to" :value="$name" maxlength="120" autocomplete="off" /></div>
    <div class="col-sm-5"><x-field name="relation" label="Who is that?" :options="array_map(__(...), $back ? ['self' => 'The sender'] + $proofs : $proofs)" value="self" /></div></div>
@unless ($due->isZero())<x-field name="collected" label="Amount collected" inputmode="decimal" :append="$shipment->currency" value="" :optional="$here->count() > 1" />@endunless
@if ($settings->needs_code && ! $back)<x-field name="code" label="Delivery code" inputmode="numeric" maxlength="12" autocomplete="off" hint="The receiver got it by email, or can ask your company for it." />@endif
<fieldset class="mb-3"><legend class="form-label">{{ __('Signature') }}@unless ($settings->needs_signature) <span class="optional">({{ __('optional') }})</span>@endunless</legend>
    <div class="signature" data-signature><canvas width="900" height="300" role="img" aria-label="{{ __('Sign here with a finger or the mouse') }}"></canvas><input type="hidden" name="signature"><span class="signature-hint" aria-hidden="true">{{ __('Sign here') }}</span><button type="button" class="btn btn-sm btn-plain" data-signature-clear>{{ __('Clear') }}</button></div></fieldset>
<x-field name="photo" type="file" label="Photo" accept="image/*" :capture="$door ? 'environment' : null" data-shrink :optional="! $settings->needs_photo" />
@if ($here->count() > 1 && ! $back)<details class="mb-3" @if (old('partial')) open @endif data-partial><summary>{{ __('Not all pieces are taken') }}</summary>
    <fieldset class="mt-2"><legend class="visually-hidden">{{ __('Pieces the receiver takes') }}</legend><input type="hidden" name="partial" value="0"><p class="soft small">{{ __('Tick what the receiver takes. The other pieces become a return with their own number.') }}</p>
        @foreach ($here as $p)<div class="form-check"><input class="form-check-input" type="checkbox" name="pieces[]" value="{{ $p->barcode }}" id="piece-{{ $p->id }}" @checked(in_array($p->barcode, old('pieces', $here->pluck('barcode')->all()), true))><label class="form-check-label" for="piece-{{ $p->id }}"><span class="mono">{{ $p->barcode }}</span> {{ $p->contents }}</label></div>@endforeach</fieldset></details>@endif
<x-field name="note" label="Note" maxlength="500" optional />
@if ($settings->needs_position)<p class="soft small" data-position-state role="status">{{ __('Finding your position…') }}</p>@endif
@error('signature')<div class="invalid-feedback mb-3">{{ $message }}</div>@enderror
