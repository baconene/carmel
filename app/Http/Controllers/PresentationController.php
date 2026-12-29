<?php

namespace App\Http\Controllers;

use App\Services\PresentationLibrary;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PresentationController extends Controller
{
    public function __construct(private PresentationLibrary $library) {}

    /**
     * Public URL. Guests see it only while it is public; signed-in users always can.
     */
    public function show(Request $request, string $slug): Response
    {
        $presentation = $this->library->find($slug);

        abort_if($presentation === null, 404);
        abort_if(! $presentation['public'] && $request->user() === null, 404);

        return $this->html($this->library->path($slug), $presentation['pdf'], '/docs/'.$slug);
    }

    /**
     * A sub-page (/docs/{slug}/{page}), under the same visibility rule as its presentation.
     */
    public function showPage(Request $request, string $slug, string $page): Response
    {
        $found = $this->library->findPage($slug, $page);

        abort_if($found === null, 404);
        abort_if(! $found['presentation']['public'] && $request->user() === null, 404);

        return $this->html($this->library->pagePath($slug, $page), $found['page']['pdf'], '/docs/'.$slug.'/'.$page);
    }

    /**
     * PDF version of a sub-page, under the same visibility rule as its presentation.
     */
    public function pagePdf(Request $request, string $slug, string $page): BinaryFileResponse
    {
        $found = $this->library->findPage($slug, $page);

        abort_if($found === null, 404);
        abort_if(! $found['presentation']['public'] && $request->user() === null, 404);

        $file = $this->library->pagePdfPath($slug, $page);
        abort_if($file === null, 404);

        return response()->download($file, $slug.'-'.$page.'.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * A file a sub-page offers for download (a name listed in its config), under the
     * same visibility rule as its presentation.
     */
    public function pageFile(Request $request, string $slug, string $page, string $name): BinaryFileResponse
    {
        $found = $this->library->findPage($slug, $page);

        abort_if($found === null, 404);
        abort_if(! $found['presentation']['public'] && $request->user() === null, 404);

        $file = $this->library->pageFilePath($slug, $page, $name);
        abort_if($file === null, 404);

        $types = ['xml' => 'application/xml', 'json' => 'application/json', 'sql' => 'text/plain', 'txt' => 'text/plain'];
        $type = $types[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';

        return response()->download($file, $name, [
            'Content-Type' => $type,
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function html(string $file, ?string $pdf, string $url): Response
    {
        $html = (string) file_get_contents($file);

        $trail = $this->library->trailFor($url);

        if ($trail !== null) {
            $html = $this->withTrail($html, $trail);
        }

        if ($pdf !== null) {
            $html = $this->withPdfButton($html, $pdf);
        }

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * PowerPoint version of a presentation, under the same visibility rule as the page.
     */
    public function slides(Request $request, string $slug): BinaryFileResponse
    {
        $presentation = $this->library->find($slug);

        abort_if($presentation === null, 404);
        abort_if(! $presentation['public'] && $request->user() === null, 404);

        $file = $this->library->slidesPath($slug);
        abort_if($file === null, 404);

        return response()->download($file, $slug.'.pptx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * PDF version of a page, under the same visibility rule as the page.
     */
    public function pdf(Request $request, string $slug): BinaryFileResponse
    {
        $presentation = $this->library->find($slug);

        abort_if($presentation === null, 404);
        abort_if(! $presentation['public'] && $request->user() === null, 404);

        $file = $this->library->pdfPath($slug);
        abort_if($file === null, 404);

        return response()->download($file, $slug.'.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Adds a "Download PDF" bar at the top of the page. It is not printed, so it never
     * shows in the PDF itself.
     */
    private function withPdfButton(string $html, string $url): string
    {
        $href = htmlspecialchars($url, ENT_QUOTES);
        $bar = '<style>.cm-pdf-bar{display:flex;justify-content:flex-end;padding:10px max(5vw,16px) 0}'
            .'.cm-pdf-bar a{display:inline-flex;align-items:center;gap:6px;font:600 14px/1 system-ui,-apple-system,"Segoe UI",sans-serif;'
            .'color:#fff;background:#0b6e69;border-radius:6px;padding:9px 14px;text-decoration:none}'
            .'.cm-pdf-bar a:hover{background:#09534f}.cm-pdf-bar a:focus-visible{outline:3px solid #5cc2b9;outline-offset:2px}'
            .'@media print{.cm-pdf-bar{display:none}}</style>'
            .'<div class="cm-pdf-bar"><a href="'.$href.'" download>'
            .'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>'
            .'Download PDF</a></div>';

        $added = preg_replace('/<body\b[^>]*>/i', '$0'.$bar, $html, 1, $count);

        return is_string($added) && $count === 1 ? $added : $bar.$html;
    }

    /**
     * Adds the trail's process-flow navigation: a sticky column on the left on wide
     * screens, a sticky strip at the top on narrow ones. Groups are numbered; a group
     * of several documents lists them as lettered steps. The page's own back links
     * (.crumbs, p.pages) are hidden, since the trail replaces them. Not printed.
     *
     * @param  array{title: string, date: string, groups: list<array{label: string, note: string, url?: string, current: bool, steps: list<array{label: string, note: string, url: string, current: bool}>}>}  $trail
     */
    private function withTrail(string $html, array $trail): string
    {
        $e = fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);
        $letters = range('a', 'z');

        $items = '';

        foreach ($trail['groups'] as $g => $group) {
            $class = 'cm-tg'.($group['current'] ? ' cm-tg-on' : '');
            $label = '<i>'.($g + 1).'</i><span><b>'.$e($group['label']).'</b><small>'.$e($group['note']).'</small></span>';

            if (isset($group['url'])) {
                $current = $group['current'] ? ' aria-current="page"' : '';
                $items .= '<li class="'.$class.'"><a class="cm-tg-h" href="'.$e($group['url']).'"'.$current.'>'.$label.'</a></li>';

                continue;
            }

            $steps = '';

            foreach ($group['steps'] as $s => $step) {
                $current = $step['current'] ? ' aria-current="page"' : '';
                $steps .= '<li><a href="'.$e($step['url']).'"'.$current.'><i>'.$letters[$s].'</i>'
                    .'<span><b>'.$e($step['label']).'</b><small>'.$e($step['note']).'</small></span></a></li>';
            }

            $items .= '<li class="'.$class.'"><div class="cm-tg-h">'.$label.'</div><ol class="cm-ts">'.$steps.'</ol></li>';
        }

        $style = '<style>'
            .'.cm-trail{--tb:#fbfbfa;--ti:#1d2321;--ts:#5b6662;--tr:#d9dfdc;--ta:#0b6e69;--tx:#fff;'
            .'font:14px/1.35 system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--ti);background:var(--tb);z-index:60;box-sizing:border-box}'
            .':root[data-theme=dark] .cm-trail{--tb:#141817;--ti:#e6ebe9;--ts:#9aa6a2;--tr:#2f3836;--ta:#5cc2b9;--tx:#0d1211}'
            .'@media (prefers-color-scheme:dark){:root:not([data-theme=light]) .cm-trail{--tb:#141817;--ti:#e6ebe9;--ts:#9aa6a2;--tr:#2f3836;--ta:#5cc2b9;--tx:#0d1211}}'
            .'.cm-trail *{box-sizing:border-box}'
            .'.cm-trail-h{margin:0 0 20px;display:flex;flex-direction:column;gap:2px}'
            .'.cm-trail-h b{font-size:16px;letter-spacing:-.01em}.cm-trail-h span{font-size:13px;color:var(--ts)}'
            .'.cm-trail ol{list-style:none;margin:0;padding:0}.cm-trail li{margin:0;position:relative}'
            .'.cm-tg-h,.cm-ts a{display:flex;gap:12px;align-items:flex-start;color:var(--ti);text-decoration:none;border-radius:6px}'
            .'.cm-trail a:hover b{text-decoration:underline}.cm-trail a:focus-visible{outline:3px solid var(--ta);outline-offset:2px}'
            .'.cm-trail i{flex:none;display:grid;place-items:center;font:600 12px/1 system-ui,sans-serif;font-style:normal;border-radius:50%;position:relative;z-index:1}'
            .'.cm-tg-h i{width:28px;height:28px;background:var(--ti);color:var(--tb)}'
            .'.cm-tg-on>.cm-tg-h i{background:var(--ta);color:var(--tx)}'
            .'.cm-tg-h b{font-size:15px}.cm-tg-on>.cm-tg-h b{color:var(--ta)}'
            .'.cm-ts i{width:22px;height:22px;background:var(--tb);color:var(--ts);border:2px solid var(--tr);font-size:11px}'
            .'.cm-trail span{display:flex;flex-direction:column;min-width:0;padding-top:4px}.cm-ts span{padding-top:2px}'
            .'.cm-trail small{font-size:12.5px;color:var(--ts)}'
            .'.cm-ts a[aria-current] i{background:var(--ta);border-color:var(--ta);color:var(--tx)}'
            .'.cm-ts a[aria-current] b{color:var(--ta)}'
            .'.crumbs,p.pages{display:none!important}'
            .'@media (min-width:1200px){body{margin-left:280px}'
            .'.cm-trail{position:fixed;top:0;bottom:0;left:0;width:280px;overflow-y:auto;border-right:1px solid var(--tr);'
            .'padding:28px 20px 28px max(20px,env(safe-area-inset-left,0px))}'
            .'.cm-tg+.cm-tg{margin-top:14px;padding-top:14px;border-top:1px solid var(--tr)}'
            .'.cm-ts{margin:10px 0 0 3px;position:relative}'
            .'.cm-ts::before{content:"";position:absolute;left:10px;top:14px;bottom:24px;width:2px;background:var(--tr)}'
            .'.cm-ts a{padding:5px 0}}'
            .'@media (max-width:1199.98px){.cm-trail{position:sticky;top:0;border-bottom:1px solid var(--tr);'
            .'padding:8px max(5vw,16px,env(safe-area-inset-right,0px)) 8px max(5vw,16px,env(safe-area-inset-left,0px))}'
            .'.cm-trail-h,.cm-trail small{display:none}'
            .'.cm-trail>ol{display:flex;gap:10px;overflow-x:auto;scrollbar-width:thin}'
            .'.cm-tg,.cm-ts{display:flex;align-items:center;gap:6px;flex:none}'
            .'.cm-tg+.cm-tg{border-left:1px solid var(--tr);padding-left:10px}'
            .'.cm-tg-h,.cm-ts a{align-items:center;gap:7px;white-space:nowrap;padding:4px 6px 4px 2px}'
            .'.cm-tg-h i{width:24px;height:24px}.cm-tg-h b{font-size:14px}.cm-trail span{padding-top:0}'
            .'.cm-ts li:not(:last-child) a::after{content:"";position:absolute;right:-5px;top:50%;width:4px;height:2px;background:var(--tr)}}'
            .'@media print{.cm-trail{display:none}body{margin-left:0}}'
            .'</style>';

        $nav = $style.'<nav class="cm-trail" aria-label="'.$e($trail['title'].', '.$trail['date']).'">'
            .'<p class="cm-trail-h"><b>'.$e($trail['title']).'</b><span>Changes of '.$e($trail['date']).'</span></p>'
            .'<ol>'.$items.'</ol></nav>'
            .'<script>(function(){function c(){var a=document.querySelector(".cm-trail [aria-current]"),o=document.querySelector(".cm-trail>ol");'
            .'if(a&&o&&o.scrollWidth>o.clientWidth){var r=a.getBoundingClientRect(),q=o.getBoundingClientRect();'
            .'o.scrollLeft+=r.left-q.left-(q.width-r.width)/2;}}c();addEventListener("load",c);})();</script>';

        $added = preg_replace_callback('/<body\b[^>]*>/i', fn (array $m): string => $m[0].$nav, $html, 1, $count);

        return is_string($added) && $count === 1 ? $added : $nav.$html;
    }

    public function index(): InertiaResponse
    {
        return Inertia::render('presentations/Index', [
            'presentations' => $this->library->all(),
        ]);
    }

    public function update(Request $request, string $slug): RedirectResponse
    {
        abort_if($this->library->find($slug) === null, 404);

        $validated = $request->validate(['public' => ['required', 'boolean']]);

        $this->library->setPublic($slug, (bool) $validated['public'], $request->user()?->id);

        return back();
    }
}
