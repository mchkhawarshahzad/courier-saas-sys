<x-field name="files[]" type="file" label="Files" hint="Up to 5, each a PDF or image of at most 5 MB." accept=".pdf,.jpg,.jpeg,.png,.webp" multiple optional />
@foreach ($errors->get('files.*') as $list)<p class="text-danger">{{ $list[0] }}</p>@endforeach
