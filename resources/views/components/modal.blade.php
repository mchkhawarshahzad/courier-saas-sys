@props(['id', 'title'])
<div class="modal fade" id="{{ $id }}" tabindex="-1" aria-labelledby="{{ $id }}-heading" aria-hidden="true" @if (old('_scope') === $id && $errors->any()) data-reopen @endif>
    <div class="modal-dialog modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title" id="{{ $id }}-heading">{{ $title }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button></div>
        <div class="modal-body">{{ $slot }}</div>
    </div></div>
</div>
