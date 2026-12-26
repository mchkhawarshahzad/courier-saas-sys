{{-- Scans one code after another without leaving the page. Extra fields go in the slot. --}}
@props(['action', 'label' => 'Scan or type a barcode', 'button' => 'Add'])
<form class="scan" method="post" action="{{ $action }}" enctype="multipart/form-data" data-scan {{ $attributes }}>
    @csrf
    <label class="form-label" for="scan-code">{{ __($label) }}</label>
    <div class="d-flex gap-2"><input class="form-control mono" id="scan-code" name="code" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="60" required><button class="btn btn-primary">{{ __($button) }}</button></div>
    {{ $slot }}
    <p class="scan-result" role="status" data-scan-result></p>
</form>
