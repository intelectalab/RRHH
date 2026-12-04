<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Platform\Application\Web\ArticleComments;
use App\Modules\Platform\Application\Web\ComplaintsBook;
use App\Modules\Platform\Application\Web\Newsletter;
use App\Modules\Platform\Application\Web\SiteChatbot;
use App\Modules\Platform\Application\Web\SitePopups;
use App\Modules\Platform\Application\Web\SocialProof;
use App\Modules\Platform\Application\Web\WebMetrics;
use App\Modules\Platform\Application\Web\WebSiteSettings;
use App\Modules\Platform\Domain\Web\WebCommentStateMachine;
use App\Modules\Platform\Domain\Web\WebPopupStateMachine;
use App\Modules\Platform\Domain\Web\WebTestimonialStateMachine;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * WEB-8 · WEB-10 a WEB-13 · Consola → Sitio web: resumen, ajustes (cookies, medición, chatbot y prueba social),
 * popups, comentarios del blog, boletín, prueba social, conversaciones del chatbot y libro de reclamaciones.
 * Cada cambio queda en la auditoría de la consola.
 */
final class WebSiteConsoleController
{
    public function __construct(
        private readonly WebSiteSettings $settings,
        private readonly SitePopups $popups,
        private readonly ArticleComments $comments,
        private readonly Newsletter $newsletter,
        private readonly SocialProof $proof,
        private readonly SiteChatbot $chatbot,
        private readonly ComplaintsBook $complaints,
        private readonly WebMetrics $metrics,
    ) {}

    public function metrics(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return response()->json(['data' => $this->metrics->summary($data['from'] ?? null, $data['to'] ?? null)]);
    }

    public function settings(): JsonResponse
    {
        return response()->json(['data' => $this->settings->all()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->settings->update($request->all(), $this->actor($request))]);
    }

    // ── Popups (WEB-11) ──────────────────────────────────────────────────────────

    public function popups(Request $request): JsonResponse
    {
        $data = $request->validate(['filter.status' => ['sometimes', 'nullable', Rule::in(['active', 'paused', 'archived'])]]);

        return response()->json(['data' => $this->popups->list($data['filter']['status'] ?? null)]);
    }

    public function showPopup(string $id): JsonResponse
    {
        return response()->json(['data' => $this->popups->show($id)]);
    }

    public function storePopup(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->popups->create($request->validate($this->popupRules(true)), $this->actor($request))], 201);
    }

    public function updatePopup(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->popups->update($id, $request->validate($this->popupRules(false)), $this->actor($request))]);
    }

    public function pausePopup(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->popups->transition($id, WebPopupStateMachine::PAUSE, $this->actor($request))]);
    }

    public function activatePopup(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->popups->transition($id, WebPopupStateMachine::ACTIVATE, $this->actor($request))]);
    }

    public function archivePopup(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->popups->transition($id, WebPopupStateMachine::ARCHIVE, $this->actor($request))]);
    }

    // ── Comentarios y boletín (WEB-8) ───────────────────────────────────────────

    public function comments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter.status' => ['sometimes', 'nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'filter.article_slug' => ['sometimes', 'nullable', 'string', 'max:200'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->comments->list($data['filter']['status'] ?? null, $data['filter']['article_slug'] ?? null,
            (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25)));
    }

    public function approveComment(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->comments->moderate($id, WebCommentStateMachine::APPROVE, $this->actor($request))]);
    }

    public function rejectComment(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->comments->moderate($id, WebCommentStateMachine::REJECT, $this->actor($request))]);
    }

    public function newsletter(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter.status' => ['sometimes', 'nullable', Rule::in(['pending', 'confirmed', 'unsubscribed'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->newsletter->list($data['filter']['status'] ?? null, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25)));
    }

    // ── Prueba social (WEB-13) ──────────────────────────────────────────────────

    public function testimonials(Request $request): JsonResponse
    {
        $data = $request->validate(['filter.status' => ['sometimes', 'nullable', Rule::in(['draft', 'published', 'archived'])]]);

        return response()->json(['data' => $this->proof->list($data['filter']['status'] ?? null)]);
    }

    public function storeTestimonial(Request $request): JsonResponse
    {
        $data = $request->validate($this->testimonialRules(true));

        return response()->json(['data' => $this->proof->create($data, $this->actor($request))], 201);
    }

    public function updateTestimonial(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->proof->update($id, $request->validate($this->testimonialRules(false)), $this->actor($request))]);
    }

    public function confirmTestimonialPermission(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['permission_note' => ['required', 'string', 'min:5', 'max:1000']]);

        return response()->json(['data' => $this->proof->confirmPermission($id, $data['permission_note'], $this->actor($request))]);
    }

    public function publishTestimonial(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->proof->transition($id, WebTestimonialStateMachine::PUBLISH, $this->actor($request))]);
    }

    public function archiveTestimonial(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->proof->transition($id, WebTestimonialStateMachine::ARCHIVE, $this->actor($request))]);
    }

    // ── Chatbot (WEB-10) ────────────────────────────────────────────────────────

    public function chatSessions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter.handoff' => ['sometimes', 'nullable', Rule::in(['none', 'sales', 'whatsapp', 'lead'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->chatbot->list($data['filter']['handoff'] ?? null, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25)));
    }

    public function chatSession(string $id): JsonResponse
    {
        return response()->json(['data' => $this->chatbot->show($id)]);
    }

    // ── Libro de reclamaciones (WEB-12) ─────────────────────────────────────────

    public function complaints(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter.status' => ['sometimes', 'nullable', Rule::in(['received', 'in_review', 'answered', 'closed'])],
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->complaints->list($data['filter']['status'] ?? null, $data['q'] ?? null, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25)));
    }

    public function complaint(string $id): JsonResponse
    {
        return response()->json(['data' => $this->complaints->show($id)]);
    }

    public function reviewComplaint(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->complaints->review($id, $this->actor($request))]);
    }

    public function answerComplaint(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['answer' => ['required', 'string', 'min:10', 'max:10000']]);

        return response()->json(['data' => $this->complaints->answer($id, $data['answer'], $this->actor($request))]);
    }

    public function closeComplaint(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->complaints->close($id, $this->actor($request))]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function popupRules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:2', 'max:120'],
            'trigger' => [$req, Rule::in(['exit', 'scroll', 'time'])],
            'trigger_value' => ['sometimes', 'integer', 'min:0', 'max:600'],
            'pages' => ['sometimes', 'nullable', 'array', 'max:30'],
            'pages.*' => ['string', 'max:200', 'regex:/^\/[A-Za-z0-9\/_*-]*$/'],
            'excluded_pages' => ['sometimes', 'nullable', 'array', 'max:30'],
            'excluded_pages.*' => ['string', 'max:200', 'regex:/^\/[A-Za-z0-9\/_*-]*$/'],
            'device' => ['sometimes', Rule::in(['all', 'desktop', 'mobile'])],
            'frequency_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'locale' => ['sometimes', 'nullable', Rule::in(['es', 'en', 'pt'])],
            'title' => [$req, 'string', 'min:2', 'max:120'],
            'body' => [$req, 'string', 'min:2', 'max:600'],
            'cta_label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'cta_href' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:/^(\/|https:\/\/)/'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function testimonialRules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'kind' => [$req, Rule::in(['testimonial', 'logo', 'figure'])],
            'client_name' => [$req, 'string', 'min:2', 'max:200'],
            'quote' => ['sometimes', 'nullable', 'required_if:kind,testimonial', 'string', 'max:1000'],
            'author_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'author_role' => ['sometimes', 'nullable', 'string', 'max:200'],
            'logo_url' => ['sometimes', 'nullable', 'required_if:kind,logo', 'string', 'max:500', 'regex:/^(\/|https:\/\/)/'],
            'figure_value' => ['sometimes', 'nullable', 'required_if:kind,figure', 'string', 'max:40'],
            'figure_label' => ['sometimes', 'nullable', 'required_if:kind,figure', 'string', 'max:200'],
            'locale' => ['sometimes', 'nullable', Rule::in(['es', 'en', 'pt'])],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ];
    }

    private function actor(Request $request): PlatformUser
    {
        $user = $request->user('platform');
        abort_unless($user instanceof PlatformUser, 401);

        return $user;
    }
}
