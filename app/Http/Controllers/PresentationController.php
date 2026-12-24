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

        return $this->html($this->library->path($slug), $presentation['pdf']);
    }

    /**
     * A sub-page (/docs/{slug}/{page}), under the same visibility rule as its presentation.
     */
    public function showPage(Request $request, string $slug, string $page): Response
    {
        $found = $this->library->findPage($slug, $page);

        abort_if($found === null, 404);
        abort_if(! $found['presentation']['public'] && $request->user() === null, 404);

        return $this->html($this->library->pagePath($slug, $page), $found['page']['pdf']);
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

    private function html(string $file, ?string $pdf): Response
    {
        $html = (string) file_get_contents($file);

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
