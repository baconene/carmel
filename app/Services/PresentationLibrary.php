<?php

namespace App\Services;

use App\Models\PresentationSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * @phpstan-type SubPage array{page: string, title: string, summary: string|null, url: string, pdf: string|null}
 * @phpstan-type Presentation array{slug: string, title: string, ticket: string|null, summary: string|null, public: bool, url: string, slides: string|null, pdf: string|null, updated: string, size: int, pages: list<SubPage>}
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

    /**
     * A sub-page of a presentation (served at /docs/{slug}/{page}), kept as {slug}--{page}.html.
     */
    public function pagePath(string $slug, string $page): string
    {
        /** @var string $root */
        $root = config('presentations.path');

        return $root.DIRECTORY_SEPARATOR.$slug.'--'.$page.'.html';
    }

    public function pagePdfPath(string $slug, string $page): ?string
    {
        $file = preg_replace('/\.html$/', '.pdf', $this->pagePath($slug, $page));

        return is_string($file) && is_file($file) ? $file : null;
    }

    /**
     * A file a sub-page offers for download, kept as files/{slug}--{page}/{name}. Only
     * names listed in the page's "files" config are served.
     */
    public function pageFilePath(string $slug, string $page, string $name): ?string
    {
        $items = config('presentations.items');
        $files = is_array($items) ? ($items[$slug]['pages'][$page]['files'] ?? null) : null;

        if (! is_array($files) || ! in_array($name, $files, true) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
            return null;
        }

        /** @var string $root */
        $root = config('presentations.path');
        $file = $root.DIRECTORY_SEPARATOR.'files'.DIRECTORY_SEPARATOR.$slug.'--'.$page.DIRECTORY_SEPARATOR.$name;

        return is_file($file) ? $file : null;
    }

    /**
     * A sub-page with its parent presentation, which sets its visibility.
     *
     * @return array{presentation: Presentation, page: SubPage}|null
     */
    public function findPage(string $slug, string $page): ?array
    {
        $presentation = $this->find($slug);

        foreach ($presentation['pages'] ?? [] as $entry) {
            if ($entry['page'] === $page) {
                return ['presentation' => $presentation, 'page' => $entry];
            }
        }

        return null;
    }

    /**
     * The trail a page belongs to, with its own group and step marked current, or null.
     *
     * @return array{title: string, date: string, groups: list<array{label: string, note: string, url?: string, current: bool, steps: list<array{label: string, note: string, url: string, current: bool}>}>}|null
     */
    public function trailFor(string $url): ?array
    {
        /** @var list<array{title: string, date: string, groups: list<array{label: string, note: string, url?: string, steps?: list<array{label: string, note: string, url: string}>}>}> $trails */
        $trails = config('presentations.trails', []);

        foreach ($trails as $trail) {
            $found = false;
            $groups = [];

            foreach ($trail['groups'] as $group) {
                $steps = array_map(
                    fn (array $step): array => $step + ['current' => $step['url'] === $url],
                    $group['steps'] ?? [],
                );
                $current = ($group['url'] ?? null) === $url || in_array(true, array_column($steps, 'current'), true);
                $found = $found || $current;
                $groups[] = ['steps' => $steps, 'current' => $current] + $group;
            }

            if ($found) {
                return ['title' => $trail['title'], 'date' => $trail['date'], 'groups' => $groups];
            }
        }

        return null;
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
            'pages' => $this->describePages($slug, $meta),
        ];
    }

    /**
     * Sub-pages listed under the presentation's "pages" key that have a file.
     *
     * @param  array<string, mixed>  $meta
     * @return list<SubPage>
     */
    private function describePages(string $slug, array $meta): array
    {
        $pages = [];

        foreach (is_array($meta['pages'] ?? null) ? $meta['pages'] : [] as $page => $info) {
            if (! is_string($page) || ! preg_match('/^[a-z0-9-]+$/', $page) || ! is_file($this->pagePath($slug, $page))) {
                continue;
            }

            $info = is_array($info) ? $info : [];

            $pages[] = [
                'page' => $page,
                'title' => is_string($info['title'] ?? null) ? $info['title'] : $page,
                'summary' => is_string($info['summary'] ?? null) ? $info['summary'] : null,
                'url' => route('presentations.page', [$slug, $page]),
                'pdf' => $this->pagePdfPath($slug, $page) === null ? null : route('presentations.page.pdf', [$slug, $page]),
            ];
        }

        return $pages;
    }
}
