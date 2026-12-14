<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Intake\ChatbotReplyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The owner's "Balasan Chatbot" page: the bot's texts and the owner's own questions. Only while
 * Hontal shows the page for the merchant; every change waits for Hontal's approval.
 */
class ChatbotReplyController extends Controller
{
    public function __construct(private readonly ChatbotReplyService $service) {}

    public function index(Request $request): JsonResponse
    {
        return $this->overview($this->merchantId($request));
    }

    public function saveText(Request $request, string $key): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $data = $request->validate(['text' => 'present|nullable|string|max:2000']);
        $this->service->saveText($merchantId, $key, $data['text'], $request->user());
        return $this->overview($merchantId);
    }

    /** Switch an optional text on or off (waits for Hontal) */
    public function switchText(Request $request, string $key): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $data = $request->validate(['enabled' => 'required|boolean']);
        $this->service->switchText($merchantId, $key, (bool) $data['enabled'], $request->user());
        return $this->overview($merchantId);
    }

    public function storeQuestion(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $this->service->saveQuestion($merchantId, null, $this->questionData($request), $request->user());
        return $this->overview($merchantId, 201);
    }

    public function updateQuestion(Request $request, int $id): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $this->service->saveQuestion($merchantId, $id, $this->questionData($request), $request->user());
        return $this->overview($merchantId);
    }

    public function destroyQuestion(Request $request, int $id): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $this->service->deleteQuestion($merchantId, $id, $request->user());
        return $this->overview($merchantId);
    }

    /** Withdraw a change that is still waiting for Hontal */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $this->service->cancel($merchantId, $id);
        return $this->overview($merchantId);
    }

    /** "Try a sentence": which of the owner's questions a customer message would get */
    public function test(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $data = $request->validate(['text' => 'required|string|max:500']);
        return response()->json(['data' => $this->service->test($merchantId, $data['text'])]);
    }

    private function merchantId(Request $request): int
    {
        $merchantId = (int) $request->user()->merchant_id;
        abort_if(!$merchantId || !$this->service->isVisible($merchantId), 403,
            'Halaman ini belum dibuka untuk toko Anda. Hubungi Hontal untuk mengubah teks chatbot.');
        return $merchantId;
    }

    private function questionData(Request $request): array
    {
        return $request->validate([
            'title' => 'present|nullable|string|max:200', 'reply' => 'present|nullable|string|max:2000',
            'phrases' => 'present|array|max:20', 'phrases.*' => 'nullable|string|max:200',
        ]);
    }

    private function overview(int $merchantId, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->service->overview($merchantId)], $status);
    }
}
