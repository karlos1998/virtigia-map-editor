<?php

namespace App\Services;

use App\Models\User;
use App\Rules\AssetPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final class OutfitAssetService
{
    public const MAX_KILOBYTES = 5120;

    private const FORMATS = ['image/png' => 'png', 'image/gif' => 'gif'];

    public function __construct(private readonly AssetManagerService $assets) {}

    /** @return list<string> */
    public function directories(string $directory): array
    {
        $path = $this->directoryPath($directory);
        $this->assets->requireDirectory($path);
        $root = $this->directoryPath('');
        $directories = array_map(fn (string $path): string => Str::after($path, $root.'/'), $this->assets->disk()->directories($path));
        natcasesort($directories);

        return array_values($directories);
    }

    public function directoryPath(string $directory): string
    {
        if ($directory !== '') {
            Validator::make(['directory' => $directory], ['directory' => [new AssetPath, 'not_regex:/[?#]/']])->validate();
        }

        return rtrim(config('assets.dirs.outfits'), '/').($directory === '' ? '' : '/'.$directory);
    }

    public function validateDestination(string $parent, ?string $name): void
    {
        $path = $this->directoryPath($parent);
        if (! $this->assets->disk()->directoryExists($path)) {
            throw ValidationException::withMessages(['directory' => 'Katalog strojów nie istnieje.']);
        }

        if ($name !== null) {
            $destination = $this->directoryPath(ltrim($parent.'/'.$name, '/'));
            if ($this->assets->disk()->fileExists($destination)) {
                throw ValidationException::withMessages(['directory' => 'Pod ścieżką nowego katalogu istnieje już plik.']);
            }
        }
    }

    public function createDirectory(User $user, string $parent, string $name, string $source, ?string $world = null): string
    {
        Validator::make(['name' => $name], ['name' => ['required', new AssetPath(singleSegment: true), 'not_regex:/[?#]/']])->validate();
        $directory = ltrim($parent.'/'.$name, '/');
        $path = $this->directoryPath($directory);
        if ($this->assets->createDirectory($this->directoryPath($parent), $name, allowExisting: $source === 'mcp')) {
            $this->log($user, 'outfit-directory-created', $path, $source, $world);
        }

        return $directory;
    }

    public function upload(User $user, string $directory, UploadedFile $file, string $source, ?string $world = null): string
    {
        if ($file->getSize() > self::MAX_KILOBYTES * 1024) {
            throw ValidationException::withMessages(['file' => 'Plik stroju może mieć maksymalnie 5 MB.']);
        }

        $extension = $this->validateSheet(@getimagesize($file->getPathname()));
        $stem = Str::limit(Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)), 80, '') ?: 'stroj';
        $name = $stem.'-'.Str::uuid().'.'.$extension;
        $parent = $this->directoryPath($directory);
        $path = $parent.'/'.$name;
        $this->assets->upload($parent, $file, $name);

        try {
            $this->log($user, 'outfit-uploaded', $path, $source, $world);
        } catch (Throwable $exception) {
            $this->discard(ltrim($directory.'/'.$name, '/'));

            throw $exception;
        }

        return ltrim($directory.'/'.$name, '/');
    }

    public function discard(string $relativePath): void
    {
        try {
            if (! $this->assets->disk()->delete($this->directoryPath($relativePath))) {
                throw new RuntimeException('Nie można usunąć przerwanego uploadu stroju.');
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function decode(string $dataUri): string
    {
        [$header, $encoded] = array_pad(explode(',', $dataUri, 2), 2, '');
        $mime = match ($header) {
            'data:image/png;base64' => 'image/png',
            'data:image/gif;base64' => 'image/gif',
            default => null,
        };

        if ($mime === null || strlen($encoded) > 4 * (int) ceil(self::MAX_KILOBYTES * 1024 / 3)) {
            throw ValidationException::withMessages(['file' => 'Prześlij plik PNG lub GIF o rozmiarze do 5 MB.']);
        }

        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) > self::MAX_KILOBYTES * 1024) {
            throw ValidationException::withMessages(['file' => 'Plik stroju może mieć maksymalnie 5 MB i musi mieć poprawny zapis Base64.']);
        }

        $this->validateSheet(@getimagesizefromstring($bytes), $mime);

        return $bytes;
    }

    public function uploadDataUri(User $user, string $directory, string $dataUri, string $filename, string $world): string
    {
        $bytes = $this->decode($dataUri);
        $temporary = tmpfile();
        if ($temporary === false) {
            throw new RuntimeException('Nie można przygotować pliku stroju.');
        }

        try {
            if (fwrite($temporary, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Nie można zapisać tymczasowego pliku stroju.');
            }

            return $this->upload($user, $directory, new UploadedFile(stream_get_meta_data($temporary)['uri'], $filename, test: true), 'mcp', $world);
        } finally {
            fclose($temporary);
        }
    }

    private function validateSheet(array|false $image, ?string $declaredMime = null): string
    {
        $mime = $image['mime'] ?? null;
        if ($image === false || ! isset(self::FORMATS[$mime]) || ($declaredMime !== null && $mime !== $declaredMime)) {
            throw ValidationException::withMessages(['file' => 'Wybierz prawidłowy plik PNG lub GIF.']);
        }

        if ($image[0] < 4 || $image[1] < 4 || $image[0] % 4 !== 0 || $image[1] % 4 !== 0) {
            throw ValidationException::withMessages(['file' => 'Arkusz stroju musi mieć siatkę 4 × 4. Szerokość i wysokość muszą być podzielne przez 4.']);
        }

        return self::FORMATS[$mime];
    }

    private function log(User $user, string $event, string $path, string $source, ?string $world): void
    {
        $logger = activity('outfits')
            ->causedBy($user)
            ->event($event)
            ->withProperties(['path' => $path, 'source' => $source]);

        if ($world !== null) {
            $logger->tap(fn (Activity $activity) => $activity->world = $world);
        }

        $logger->log($event);
    }
}
