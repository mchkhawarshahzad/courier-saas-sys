<div class="mb-3">
    <label class="form-label" for="logo">{{ __('Logo') }} <span class="optional">({{ __('optional') }})</span></label>
    @if ($tenant->logo_file_id)<div class="d-flex align-items-center gap-3 mb-2"><img src="{{ route('tenant.logo', ['v' => $tenant->logo_file_id]) }}" alt="{{ __('Current logo') }}" style="max-height:56px;max-width:200px"><div class="form-check"><input class="form-check-input" type="checkbox" name="remove_logo" value="1" id="remove_logo"><label class="form-check-label" for="remove_logo">{{ __('Remove') }}</label></div></div>@endif
    <input class="form-control @error('logo') is-invalid @enderror" type="file" id="logo" name="logo" accept="image/png,image/jpeg,image/webp" aria-describedby="logo-hint">
    <div class="form-text" id="logo-hint">{{ __('PNG, JPG or WebP. Up to 1 MB and 2000 pixels.') }}</div>@error('logo')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
@if ($whiteLabel)
    <div class="row gx-3"><div class="col-sm-6"><x-field name="brand_color" type="color" label="Main colour" :value="$tenant->brand_color ?? \App\Modules\Company\Brand::COLOR" hint="Buttons, links and highlights." /></div><div class="col-sm-6"><x-field name="accent_color" type="color" label="Accent colour" :value="$tenant->accent_color ?? \App\Modules\Company\Brand::ACCENT" hint="Small markers and counts." /></div></div>
    <p class="form-text">{{ __('Text colours adjust by themselves so everything stays readable.') }}</p>
@else
    <div class="notice"><i class="bi bi-palette" aria-hidden="true"></i><p>{{ __('Your own colours are part of plans with white-label branding.') }}</p></div>
@endif
