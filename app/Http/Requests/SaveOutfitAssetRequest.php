<?php

namespace App\Http\Requests;

use App\Rules\AssetPath;
use App\Services\OutfitAssetService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class SaveOutfitAssetRequest extends FormRequest
{
    public function rules(): array
    {
        $rules = ['directory' => ['nullable', 'string', new AssetPath, 'not_regex:/[?#]/']];

        if ($this->routeIs('assets.outfits.upload')) {
            $rules['file'] = ['required', 'file', 'mimetypes:image/png,image/gif', 'max:'.OutfitAssetService::MAX_KILOBYTES];
        } elseif ($this->routeIs('assets.outfits.directories.store')) {
            $rules['name'] = ['required', 'string', new AssetPath(singleSegment: true), 'not_regex:/[?#]/'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'file.max' => 'Plik stroju może mieć maksymalnie 5 MB.',
            'file.mimetypes' => 'Wybierz prawidłowy plik PNG lub GIF.',
            'file.uploaded' => 'Serwer nie przyjął pliku stroju.',
        ];
    }

    public function directory(): string
    {
        return $this->validated('directory') ?? '';
    }

    public function directoryName(): string
    {
        return $this->validated('name');
    }

    public function outfitFile(): UploadedFile
    {
        return $this->validated('file');
    }
}
