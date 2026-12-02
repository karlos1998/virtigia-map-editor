<?php

namespace Tests\Feature;

use App\Http\Resources\BaseItemResource;
use App\Models\BaseItem;
use App\Models\BaseItemUsageView;
use App\Models\DynamicModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class OutfitAssetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'filesystems.disks.s3.temporary_url' => null,
            'filesystems.disks.s3.url' => null,
            'filesystems.disks.s3.endpoint' => null,
        ]);
        $disk = Storage::fake('s3');
        $disk->makeDirectory('img/outfits');
        $disk->buildTemporaryUrlsUsing(fn (string $path): string => 'https://assets.example/'.$path.'?signature=test');
        $this->actingAs(User::factory()->create(['roles' => ['game_master']]))->withSession(['world' => 'test']);
    }

    protected function tearDown(): void
    {
        DynamicModel::clearGlobalConnection();

        parent::tearDown();
    }

    public function test_editor_can_create_a_directory_upload_a_sheet_and_browse_it(): void
    {
        $this->postJson(route('assets.outfits.directories.store'), ['name' => 'stroje-testowe'])
            ->assertCreated()->assertJsonPath('directory', 'stroje-testowe');
        $this->getJson(route('assets.outfits.directories.index'))
            ->assertOk()->assertJsonPath('directories', ['stroje-testowe']);

        $file = UploadedFile::fake()->image('Strój testowy.png', 128, 192);
        $response = $this->postJson(route('assets.outfits.upload'), ['directory' => 'stroje-testowe', 'file' => $file])
            ->assertCreated()->assertJsonStructure(['src', 'url']);
        $src = $response->json('src');

        $this->assertMatchesRegularExpression('~^stroje-testowe/stroj-testowy-[a-f0-9-]+\.png$~', $src);
        Storage::disk('s3')->assertExists('img/outfits/'.$src);
        $this->getJson(route('assets.outfits.search', ['path' => 'img/outfits/stroje-testowe']))
            ->assertOk()->assertJsonPath('0.path', 'img/outfits/'.$src);

        $activities = Activity::query()->inLog('outfits')->orderBy('id')->get();
        $this->assertSame(['outfit-directory-created', 'outfit-uploaded'], $activities->pluck('event')->all());
        $this->assertSame('img/outfits/'.$src, $activities[1]->getExtraProperty('path'));
        $this->assertSame('editor', $activities[1]->getExtraProperty('source'));
        $this->assertEquals($this->app['auth']->id(), $activities[1]->causer_id);
    }

    public function test_editor_rejects_oversize_or_invalid_sheets_and_paths_outside_the_root(): void
    {
        $upload = route('assets.outfits.upload');
        $this->postJson($upload, ['file' => UploadedFile::fake()->image('large.png', 128, 192)->size(5121)])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($upload, ['file' => UploadedFile::fake()->image('bad.png', 129, 192)])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($upload, ['file' => UploadedFile::fake()->image('small.png', 1, 1)])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($upload, ['file' => UploadedFile::fake()->image('valid.png', 128, 192), 'directory' => '../npc'])
            ->assertUnprocessable()->assertJsonValidationErrors('directory');
        $this->postJson(route('assets.outfits.directories.store'), ['name' => 'foo/bar'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->getJson(route('assets.outfits.search', ['path' => 'img/outfits-other']))
            ->assertUnprocessable()->assertJsonValidationErrors('path');

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, Activity::query()->inLog('outfits')->count());
    }

    public function test_item_resource_preserves_the_saved_path_and_exposes_a_separate_tooltip_url(): void
    {
        $src = 'retro/rycerz.gif';
        $item = new BaseItem(['attributes' => ['useOutfit' => ['src' => $src, 'time' => 0]]]);

        $resource = (new BaseItemResource($item->setRelation('usageView', new BaseItemUsageView(['is_in_use' => false]))))->resolve();

        $this->assertSame($src, $resource['attributes']['useOutfit']['src']);
        $this->assertSame('https://assets.example/img/outfits/retro/rycerz.gif?signature=test', $resource['outfit_url']);
    }
}
