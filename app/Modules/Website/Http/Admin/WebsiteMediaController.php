<?php

namespace App\Modules\Website\Http\Admin;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Website\Models\WebsiteBanner;
use App\Modules\Website\Models\WebsiteSection;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Pictures for pages and banners. */
class WebsiteMediaController
{
    public function index(Request $request): View|JsonResponse
    {
        $files = StoredFile::query()->where('kind', 'website')->latest('id')->paginate(48);

        return $request->expectsJson() ? response()->json(['files' => $files->getCollection()->map($this->shape(...)), 'next' => $files->nextPageUrl()]) : view('tenant.website.media', ['files' => $files]);
    }

    public function store(Request $request, TenantStorage $storage): JsonResponse|RedirectResponse
    {
        // No SVG: it can carry scripts.
        $file = $request->validate(['file' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096', 'dimensions:max_width=5000,max_height=5000']], [
            'file.dimensions' => __('The image is larger than 5000 pixels. Make it smaller first.'),
        ])['file'];
        $stored = $storage->store($file, 'website');

        return $request->expectsJson() ? response()->json($this->shape($stored), 201) : back()->with('status', __('Image added.'));
    }

    public function destroy(string $file, TenantStorage $storage): RedirectResponse
    {
        $stored = StoredFile::query()->where('kind', 'website')->where('ulid', $file)->firstOrFail();
        $used = WebsiteBanner::query()->where('image_file_id', $stored->id)->exists() || WebsiteSection::query()->where('content', 'like', "%{$stored->ulid}%")->exists();

        if ($used) {
            throw new DomainRuleViolation(__('A page or banner still shows this image. Remove it there first.'));
        }

        $storage->delete($stored);

        return back()->with('status', __('Image deleted.'));
    }

    /** @return array{id: string, name: string, url: string} */
    private function shape(StoredFile $file): array
    {
        return ['id' => $file->ulid, 'name' => $file->original_name, 'url' => route('tenant.media', $file->ulid)];
    }
}
