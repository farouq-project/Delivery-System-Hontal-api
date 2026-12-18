<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\MerchantPublicPage;
use App\Services\BusinessPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The merchant's public business page: the owner publishes it and picks what shows; anyone can
 * read a published page (app.hontal.id/toko/{slug}).
 */
class BusinessPageController extends Controller
{
    public function __construct(private readonly BusinessPage $pages) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->overview($this->merchant($request))]);
    }

    public function update(Request $request): JsonResponse
    {
        $merchant = $this->merchant($request);
        $page = $this->pages->forMerchant($merchant);
        $data = $request->validate([
            'enabled'       => ['sometimes', 'boolean'],
            'slug'          => ['sometimes', 'string', 'max:60',
                                Rule::unique('merchant_public_pages', 'slug')->ignore($merchant->id, 'merchant_id')],
            'description'   => ['sometimes', 'nullable', 'string', 'max:500'],
            'show_address'  => ['sometimes', 'boolean'],
            'show_phone'    => ['sometimes', 'boolean'],
            'show_email'    => ['sometimes', 'boolean'],
            'show_hours'    => ['sometimes', 'boolean'],
            'show_products' => ['sometimes', 'boolean'],
        ], ['slug.unique' => 'This page name is taken. Choose another.']);

        if (isset($data['slug'])) {
            $data['slug'] = strtolower(trim($data['slug']));
            if (!BusinessPage::validSlug($data['slug'])) {
                $message = 'Use 3-60 lowercase letters, numbers and dashes.';
                return response()->json(['message' => $message, 'errors' => ['slug' => [$message]]], 422);
            }
        }
        if (array_key_exists('description', $data)) {
            $data['description'] = trim((string) $data['description']) ?: null;
        }
        $page->fill($data);
        if ($page->enabled && !$page->published_at) {
            $page->published_at = now();
        }
        $page->save();
        return response()->json(['data' => $this->overview($merchant)]);
    }

    /** A published page, for app.hontal.id/toko/{slug} */
    public function publicShow(string $slug): JsonResponse
    {
        $page = MerchantPublicPage::where('slug', strtolower($slug))->where('enabled', true)->first();
        abort_unless($page, 404, 'Page not found.');
        return response()->json(['data' => $this->pages->publicData($page)]);
    }

    private function overview(Merchant $merchant): array
    {
        $page = $this->pages->forMerchant($merchant);
        return [
            'enabled' => $page->enabled, 'slug' => $page->slug, 'url' => BusinessPage::url($page->slug), 'description' => $page->description,
            'show_address' => $page->show_address, 'show_phone' => $page->show_phone, 'show_email' => $page->show_email,
            'show_hours' => $page->show_hours, 'show_products' => $page->show_products,
            'published_at' => $page->published_at, 'saved' => $page->exists,
            // What the page shows with these switches (also before it is published)
            'preview' => $this->pages->publicData($page),
        ];
    }

    private function merchant(Request $request): Merchant
    {
        $id = $request->user()->merchant_id;
        abort_unless($id, 422, 'This needs a merchant account.');
        return Merchant::withoutGlobalScopes()->findOrFail($id);
    }
}
