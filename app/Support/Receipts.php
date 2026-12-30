<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Files that prove a payment. Kept out of the web folder: they are only served by a route that has
 * already checked who is asking (the owner's session, or the link of who paid or who received).
 */
final class Receipts
{
    /** What a name looks like in a URL: 40 random characters and the type found in the content. */
    public const PATTERN = '[A-Za-z0-9]{40}\.[a-z]{3,4}';

    public const RULES = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'];

    public const MESSAGES = [
        'receipt.file' => 'No se pudo leer el comprobante. Adjúntalo de nuevo.',
        'receipt.uploaded' => 'No se pudo subir el comprobante. Prueba con un archivo más liviano (máximo 10 MB).',
        'receipt.mimes' => 'El comprobante debe ser una imagen (JPG, PNG o WebP) o un PDF.',
        'receipt.max' => 'El comprobante no puede pesar más de 10 MB.',
    ];

    private const FOLDER = 'receipts';

    /** Keeps the file and returns its name; null when there is none. */
    public static function store(?UploadedFile $file): ?string
    {
        return $file ? basename($file->store(self::FOLDER, 'local')) : null;
    }

    public static function delete(?string $name): void
    {
        if ($name) {
            Storage::disk('local')->delete(self::FOLDER.'/'.$name);
        }
    }

    /** The caller has already checked that whoever asks may see it. */
    public static function response(string $name): StreamedResponse
    {
        $path = self::FOLDER.'/'.$name;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, 'comprobante.'.pathinfo($name, PATHINFO_EXTENSION), [
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Its address in the panel, for the owner. */
    public static function panelUrl(?string $name): ?string
    {
        return $name ? route('filament.app.receipt', $name) : null;
    }
}
