<?php

namespace App\Http\Controllers;

use App\Models\MenuGacha;
use App\Support\MenuGachaCsvImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MenuGachaController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $menuGacha = $request->user()->menuGachas()->create([
            'name' => '新しいメニューガチャ',
        ]);

        return redirect()->route('menu-gachas.show', ['id' => $menuGacha->getKey()]);
    }

    public function show(Request $request, int $id): View
    {
        $menuGacha = MenuGacha::with(['items.flags', 'flags', 'user'])->findOrFail($id);
        $isOwner = $request->user() !== null && $menuGacha->user_id === $request->user()->getKey();

        abort_unless($isOwner || $menuGacha->is_published, 404);

        return view('menu-gachas.show', ['menuGacha' => $menuGacha, 'isOwner' => $isOwner]);
    }

    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $menuGacha = $request->user()->menuGachas()->findOrFail($id);
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'is_published' => ['sometimes', 'required', 'boolean'],
            'items' => ['sometimes', 'array'],
            'items.*' => ['array:item_name,price,flag_ids'],
            'items.*.flag_ids' => ['sometimes', 'array'],
            'items.*.flag_ids.*' => ['integer', 'distinct', Rule::exists('menu_gacha_flags', 'id')->where('menu_gacha_id', $menuGacha->getKey())],
            'flags' => ['sometimes', 'array'],
        ];

        foreach ($request->input('flags', []) as $flagId => $_) {
            $flag = $menuGacha->flags()->findOrFail($flagId);
            $rules["flags.{$flagId}.name"] = [
                'required', 'string', 'max:255',
                Rule::unique('menu_gacha_flags', 'name')->where('menu_gacha_id', $menuGacha->getKey())->ignore($flag->getKey()),
            ];
        }

        $validated = $request->validate($rules);

        DB::transaction(function () use ($menuGacha, $validated): void {
            $menuGacha->update([
                'name' => $validated['name'],
                'is_published' => $validated['is_published'] ?? $menuGacha->is_published,
            ]);

            foreach ($validated['items'] ?? [] as $itemId => $itemData) {
                $item = $menuGacha->items()->findOrFail($itemId);
                $item->update(collect($itemData)->only(['item_name', 'price'])->all());
                $item->flags()->sync($itemData['flag_ids'] ?? []);
            }

            foreach ($validated['flags'] ?? [] as $flagId => $flagData) {
                $menuGacha->flags()->findOrFail($flagId)->update(['name' => $flagData['name']]);
            }
        });

        if ($request->expectsJson()) {
            return response()->json(['message' => 'メニューガチャを更新しました。']);
        }

        return redirect()
            ->route('menu-gachas.show', ['id' => $menuGacha->getKey(), 'tab' => 'edit'])
            ->with('message', 'メニューガチャを更新しました。');
    }

    public function storeItem(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $menuGacha = $request->user()->menuGachas()->findOrFail($id);
        $validated = $request->validate([
            'new_item_name' => ['required', 'string', 'max:255'],
            'new_price' => ['required', 'integer', 'min:0'],
            'new_flag_ids' => ['sometimes', 'array'],
            'new_flag_ids.*' => ['integer', 'distinct', Rule::exists('menu_gacha_flags', 'id')->where('menu_gacha_id', $menuGacha->getKey())],
        ]);

        $itemId = DB::transaction(function () use ($menuGacha, $validated): int {
            $item = $menuGacha->items()->create([
                'item_name' => $validated['new_item_name'],
                'price' => $validated['new_price'],
            ]);
            $item->flags()->sync($validated['new_flag_ids'] ?? []);

            return $item->getKey();
        });

        if ($request->expectsJson()) {
            return response()->json(['message' => '食事を追加しました。', 'itemId' => $itemId]);
        }

        return redirect()
            ->route('menu-gachas.show', ['id' => $menuGacha->getKey(), 'tab' => 'edit'])
            ->with('message', '食事を追加しました。');
    }

    public function importCsv(Request $request, int $id, MenuGachaCsvImporter $csvImporter): RedirectResponse
    {
        $menuGacha = $request->user()->menuGachas()->findOrFail($id);
        $validated = $request->validate([
            'csv_file' => ['required', 'file', 'extensions:csv', 'max:2048'],
            'confirmed' => ['sometimes', 'boolean'],
        ]);

        $csv = $csvImporter->parse($validated['csv_file']);
        $isConfirmed = $request->boolean('confirmed');

        DB::transaction(function () use ($menuGacha, $csv, $isConfirmed): void {
            if (($menuGacha->items()->exists() || $menuGacha->flags()->exists()) && ! $isConfirmed) {
                throw ValidationException::withMessages([
                    'csv_file' => '既存データがあります。置き換えを確認してからCSVを読み込んでください。',
                ]);
            }

            $menuGacha->items()->delete();
            $menuGacha->flags()->delete();

            $flagIdsByName = [];

            foreach ($csv['flags'] as $flagName) {
                $flagIdsByName[$flagName] = $menuGacha->flags()->create(['name' => $flagName])->getKey();
            }

            foreach ($csv['items'] as $itemData) {
                $item = $menuGacha->items()->create([
                    'item_name' => $itemData['name'],
                    'price' => $itemData['price'],
                ]);
                $item->flags()->sync(array_map(
                    static fn (string $flagName): int => $flagIdsByName[$flagName],
                    $itemData['flag_names'],
                ));
            }
        });

        return redirect()
            ->route('menu-gachas.show', ['id' => $menuGacha->getKey(), 'tab' => 'edit'])
            ->with('message', sprintf(
                'CSVから食事%d件、フラグ%d件を読み込みました。',
                count($csv['items']),
                count($csv['flags']),
            ));
    }

    public function destroyItem(Request $request, int $id, int $itemId): RedirectResponse|JsonResponse
    {
        $menuGacha = $request->user()->menuGachas()->findOrFail($id);
        $menuGacha->items()->findOrFail($itemId)->delete();

        if ($request->expectsJson()) {
            return response()->json(['message' => '食事を削除しました。']);
        }

        return redirect()
            ->route('menu-gachas.show', ['id' => $menuGacha->getKey(), 'tab' => 'edit'])
            ->with('message', '食事を削除しました。');
    }
}
