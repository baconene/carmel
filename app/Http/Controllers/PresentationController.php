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
     * screens, a sticky strip at the top on narrow ones. The page's own back links
     * (.crumbs, p.pages) are hidden, since the trail replaces them. Not printed.
     *
     * @param  array{title: string, date: string, steps: list<array{group: string, label: string, note: string, url: string, current: bool}>}  $trail
     */
    private function withTrail(string $html, array $trail): string
    {
        $e = fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);

        $items = '';
        $group = null;

        foreach ($trail['steps'] as $i => $step) {
            $head = $step['group'] !== $group ? '<span class="cm-trail-g">'.$e($step['group']).'</span>' : '';
            $group = $step['group'];
            $current = $step['current'] ? ' aria-current="page"' : '';

            $items .= '<li'.($head !== '' ? ' class="cm-trail-first"' : '').'>'.$head
                .'<a href="'.$e($step['url']).'"'.$current.'><i>'.($i + 1).'</i>'
                .'<span><b>'.$e($step['label']).'</b><small>'.$e($step['note']).'</small></span></a></li>';
        }

        $style = '<style>'
            .'.cm-trail{--tb:#fbfbfa;--ti:#1d2321;--ts:#5b6662;--tr:#d9dfdc;--ta:#0b6e69;--tx:#fff;'
            .'font:14px/1.35 system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--ti);background:var(--tb);z-index:60;box-sizing:border-box}'
            .':root[data-theme=dark] .cm-trail{--tb:#141817;--ti:#e6ebe9;--ts:#9aa6a2;--tr:#2f3836;--ta:#5cc2b9;--tx:#0d1211}'
            .'@media (prefers-color-scheme:dark){:root:not([data-theme=light]) .cm-trail{--tb:#141817;--ti:#e6ebe9;--ts:#9aa6a2;--tr:#2f3836;--ta:#5cc2b9;--tx:#0d1211}}'
            .'.cm-trail *{box-sizing:border-box}'
            .'.cm-trail-h{margin:0 0 18px;display:flex;flex-direction:column;gap:2px}'
            .'.cm-trail-h b{font-size:16px;letter-spacing:-.01em}.cm-trail-h span{font-size:13px;color:var(--ts)}'
            .'.cm-trail ol{list-style:none;margin:0;padding:0}'
            .'.cm-trail li{position:relative;margin:0}'
            .'.cm-trail-g{display:block;font:600 12px/1.2 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:var(--ts);margin:14px 0 6px 38px}'
            .'.cm-trail li:first-child .cm-trail-g{margin-top:0}'
            .'.cm-trail a{display:flex;gap:12px;align-items:flex-start;padding:6px 8px 6px 0;border-radius:6px;color:var(--ti);text-decoration:none;position:relative}'
            .'.cm-trail a:hover b{text-decoration:underline}'
            .'.cm-trail a:focus-visible{outline:3px solid var(--ta);outline-offset:2px}'
            .'.cm-trail i{flex:none;width:26px;height:26px;border-radius:50%;display:grid;place-items:center;font:600 12px/1 system-ui,sans-serif;font-style:normal;'
            .'background:var(--tb);color:var(--ts);border:2px solid var(--tr);position:relative;z-index:1}'
            .'.cm-trail a span{display:flex;flex-direction:column;min-width:0;padding-top:3px}'
            .'.cm-trail small{font-size:12.5px;color:var(--ts)}'
            .'.cm-trail a[aria-current] i{background:var(--ta);border-color:var(--ta);color:var(--tx)}'
            .'.cm-trail a[aria-current] b{color:var(--ta)}'
                        .'.crumbs,p.pages{display:none!important}'
            .'@media (min-width:1200px){body{margin-left:264px}'
            .'.cm-trail{position:fixed;top:0;bottom:0;left:0;width:264px;overflow-y:auto;border-right:1px solid var(--tr);'
            .'padding:28px 20px 28px max(20px,env(safe-area-inset-left,0px))}'
            .'.cm-trail ol{position:relative}.cm-trail ol::before{content:"";position:absolute;left:12px;top:40px;bottom:30px;width:2px;background:var(--tr)}}'
            .'@media (max-width:1199.98px){.cm-trail{position:sticky;top:0;border-bottom:1px solid var(--tr);'
            .'padding:8px max(5vw,16px,env(safe-area-inset-right,0px)) 8px max(5vw,16px,env(safe-area-inset-left,0px))}'
            .'.cm-trail-h,.cm-trail-g,.cm-trail small{display:none}'
            .'.cm-trail ol{display:flex;gap:6px;overflow-x:auto;scrollbar-width:thin}'
            .'.cm-trail li{flex:none}.cm-trail a{align-items:center;gap:8px;padding:4px 10px 4px 4px;white-space:nowrap}'
            .'.cm-trail a span{padding-top:0}.cm-trail i{width:24px;height:24px}'
            .'.cm-trail li:not(:last-child) a::after{content:"";position:absolute;right:-6px;top:50%;width:6px;height:2px;background:var(--tr)}}'
            .'@media print{.cm-trail{display:none}body{margin-left:0}}'
            .'</style>';

        $nav = $style.'<nav class="cm-trail" aria-label="'.$e($trail['title'].', '.$trail['date']).'">'
            .'<p class="cm-trail-h"><b>'.$e($trail['title']).'</b><span>Changes of '.$e($trail['date']).'</span></p>'
            .'<ol>'.$items.'</ol></nav>'
            .'<script>(function(){function c(){var a=document.querySelector(".cm-trail [aria-current]"),o=a&&a.closest("ol");'
            .'if(o&&o.scrollWidth>o.clientWidth){o.scrollLeft=a.parentNode.offsetLeft-o.offsetLeft-(o.clientWidth-a.offsetWidth)/2;}}'
            .'c();addEventListener("load",c);})();</script>';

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
