<?php

namespace App\Modules\Dispatch\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Dispatch\Geo;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/** Reads the hand-over form that riders, dispatchers and the counter share. */
class HandOverForm
{
    /** @return array<string, mixed> what DeliveryRecorder expects */
    public static function read(Request $request): array
    {
        $data = $request->validate([
            'operation_id' => ['required', 'uuid'], 'recipient' => ['required', 'string', 'max:120'], 'relation' => ['nullable', Rule::in(array_keys(ProofOfDelivery::RELATIONS))],
            'signature' => ['nullable', 'string', 'max:400000'], 'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'], 'code' => ['nullable', 'string', 'max:12'],
            'collected' => ['nullable', 'decimal:0,4', 'min:0'], 'note' => ['nullable', 'string', 'max:500'], 'partial' => ['nullable', 'boolean'], 'pieces' => ['nullable', 'array'], 'pieces.*' => ['string', 'max:60'], ...Geo::rules(),
        ], ['recipient.required' => __('Enter the name of the person who received the parcel.')], ['collected' => __('amount')]);

        return [
            'operation_id' => $data['operation_id'], 'recipient' => $data['recipient'], 'relation' => $data['relation'] ?? null, 'signature' => self::signature($data['signature'] ?? null),
            'photo' => $data['photo'] ?? null, 'code' => ($data['code'] ?? '') ?: null, 'collected' => $data['collected'] ?? null, 'note' => $data['note'] ?? null,
            'position' => Geo::position($data), 'pieces' => ($data['partial'] ?? false) ? array_values($data['pieces'] ?? []) : null,
        ];
    }

    /** The drawing arrives as a PNG in text form. */
    private static function signature(?string $drawn): ?UploadedFile
    {
        if (blank($drawn)) {
            return null;
        }

        $bytes = base64_decode((string) preg_replace('/^data:image\/png;base64,/', '', $drawn), true);
        $size = $bytes ? @getimagesizefromstring($bytes) : false;

        if (! $size || $size[2] !== IMAGETYPE_PNG || $size[0] > 2000 || $size[1] > 1000) {
            throw new DomainRuleViolation(__('The signature could not be read. Ask the receiver to sign again.'));
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'sig');
        file_put_contents($path, $bytes);
        register_shutdown_function(fn () => @unlink($path));

        return new UploadedFile($path, 'signature.png', 'image/png', null, true);
    }
}
