{{-- scope tells forms on the same page apart, so old input and errors return to the right one. --}}
@props(['action', 'method' => 'post', 'scope' => null, 'files' => false])
<form method="post" action="{{ $action }}" @if ($files) enctype="multipart/form-data" @endif {{ $attributes }} novalidate>
    @csrf
    @unless (strtolower($method) === 'post')@method($method)@endunless
    @if ($scope)<input type="hidden" name="_scope" value="{{ $scope }}">@endif
    {{ $slot }}
</form>
