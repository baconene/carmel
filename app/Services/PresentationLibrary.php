<?php

namespace App\Services;

use App\Models\PresentationSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * @phpstan-type Presentation array{slug: string, title: string, ticket: string|null, summary: string|null, public: bool, url: string, slides: string|null, pdf: string|null, updated: string, size: int}
 */
class PresentationLibrary
{
    /**
     * Every presentation that has both a config entry and a file.
     *
     * @return list<Presentation>
     */
    public function all(): array
    {
        /** @var array<string, array<string, mixed>> $items */
        $items = config('presentations.items', []);

        // Until the migration has run, fall back to the config defaults.
        $visibility = Schema::hasTable('presentation_settings')
            ? PresentationSetting::query()->whereIn('slug', array_keys($items))->pluck('is_public', 'slug')
            : collect();

        $presentations = [];

        foreach ($items as $slug => $meta) {
            $entry = $this->describe($slug, $meta, $visibility->get($slug));

            if ($entry !== null) {
                $presentations[] = $entry;
            }
        }

        return $presentations;
    }

    /**
     * @return Presentation|null
     */
    public function find(string $slug): ?array
    {
        foreach ($this->all() as $presentation) {
            if ($presentation['slug'] === $slug) {
                return $presentation;
            }
        }

        return null;
    }

    public function path(string $slug): string
    {
        /** @var string $root */
        $root = config('presentations.path');

        return $root.DIRECTORY_SEPARATOR.$slug.'.html';
    }

    /**
     * The PowerPoint version kept next to the page, if there is one.
     */
    public function slidesPath(string $slug): ?string
    {
        $file = preg_replace('/\.html$/', '.pptx', $this->path($slug));

        return is_string($file) && is_file($file) ? $file : null;
    }

    /**
     * The PDF version kept next to the page, if there is one.
     */
    public function pdfPath(string $slug): ?string
    {
        $file = preg_replace('/\.html$/', '.pdf', $this->path($slug));

        return is_string($file) && is_file($file) ? $file : null;
    }

    public function setPublic(string $slug, bool $public, ?int $userId): void
    {
        PresentationSetting::query()->updateOrCreate(
            ['slug' => $slug],
            ['is_public' => $public, 'updated_by' => $userId],
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return Presentation|null
     */
    private function describe(string $slug, array $meta, mixed $stored): ?array
    {
        if (! preg_match('/^[a-z0-9-]+$/', $slug)) {
            return null;
        }

        $file = $this->path($slug);

        if (! is_file($file)) {
            return null;
        }

        return [
            'slug' => $slug,
            'title' => is_string($meta['title'] ?? null) ? $meta['title'] : $slug,
            'ticket' => is_string($meta['ticket'] ?? null) ? $meta['ticket'] : null,
            'summary' => is_string($meta['summary'] ?? null) ? $meta['summary'] : null,
            'public' => $stored === null ? (bool) ($meta['public'] ?? false) : (bool) $stored,
            'url' => route('presentations.show', $slug),
            'slides' => $this->slidesPath($slug) === null ? null : route('presentations.slides', $slug),
            'pdf' => $this->pdfPath($slug) === null ? null : route('presentations.pdf', $slug),
            'updated' => Carbon::createFromTimestamp((int) filemtime($file))->toIso8601String(),
            'size' => (int) filesize($file),
        ];
    }
}
