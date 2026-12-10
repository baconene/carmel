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

        return response((string) file_get_contents($this->library->path($slug)), 200, [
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
