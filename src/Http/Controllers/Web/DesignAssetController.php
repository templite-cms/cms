<?php

namespace Templite\Cms\Http\Controllers\Web;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Templite\Cms\Services\Ai\Changes\DesignAssets;

final class DesignAssetController
{
    public function __invoke(string $file): BinaryFileResponse
    {
        return response()->file(DesignAssets::file($file), [
            'Content-Type' => str_ends_with($file, '.woff2') ? 'font/woff2' : 'image/jpeg',
            'Cache-Control' => 'public, max-age=604800',
            'Access-Control-Allow-Origin' => '*',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
