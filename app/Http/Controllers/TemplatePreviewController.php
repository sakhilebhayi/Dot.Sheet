<?php

namespace App\Http\Controllers;

use App\Services\TemplateCatalogue;
use App\Services\TemplatePreview;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

/**
 * The template preview (connected template library T5): what a published blueprint makes, sheet by sheet, drawn from
 * the blueprint itself. Nothing is built or saved. "Start from it" goes back to the new spreadsheet page with this
 * template offered first, so the team and the company card are chosen where they always are.
 */
class TemplatePreviewController extends Controller
{
    public function __invoke(string $key, TemplateCatalogue $templates, TemplatePreview $preview): Response
    {
        $template = $templates->find($key);
        abort_if($template === null, 404);

        /** @var View $view */
        $view = view('spreadsheets.template-preview', ['template' => $template, 'sheets' => $preview->sheets($template)]);

        return response($view)->header('Cache-Control', 'private, no-store');
    }
}
