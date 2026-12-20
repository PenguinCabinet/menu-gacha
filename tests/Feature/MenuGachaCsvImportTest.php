<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class MenuGachaCsvImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_replace_menu_items_and_flags_from_a_csv_file(): void
    {
        $user = User::factory()->create();
        $menu = $user->menuGachas()->create(['name' => 'ランチ']);
        $oldItem = $menu->items()->create(['item_name' => '旧メニュー', 'price' => 300]);
        $oldFlag = $menu->flags()->create(['name' => '旧フラグ']);
        $oldItem->flags()->attach($oldFlag);

        $response = $this->actingAs($user)->post(route('menu-gachas.items.import', ['id' => $menu->getKey()]), [
            'csv_file' => UploadedFile::fake()->createWithContent(
                'menu.csv',
                "\xEF\xBB\xBFmenu,price,学割,夜限定\r\nカレー,100,1,0\r\nうどん,200,0,1\r\n",
            ),
            'confirmed' => '1',
        ]);

        $response->assertRedirect(route('menu-gachas.show', ['id' => $menu->getKey(), 'tab' => 'edit']))
            ->assertSessionHas('message', 'CSVから食事2件、フラグ2件を読み込みました。');
        $this->assertDatabaseCount('menu_gacha_items', 2);
        $this->assertDatabaseCount('menu_gacha_flags', 2);
        $this->assertDatabaseCount('menu_gacha_flag_menu_gacha_item', 2);
        $this->assertDatabaseMissing('menu_gacha_items', ['id' => $oldItem->getKey()]);
        $this->assertDatabaseMissing('menu_gacha_flags', ['id' => $oldFlag->getKey()]);
        $this->assertDatabaseHas('menu_gacha_flags', ['menu_gacha_id' => $menu->getKey(), 'name' => '学割']);
        $this->assertDatabaseHas('menu_gacha_flags', ['menu_gacha_id' => $menu->getKey(), 'name' => '夜限定']);

        $curry = $menu->items()->where('item_name', 'カレー')->firstOrFail();
        $udon = $menu->items()->where('item_name', 'うどん')->firstOrFail();
        $this->assertSame(['学割'], $curry->flags()->pluck('name')->all());
        $this->assertSame(['夜限定'], $udon->flags()->pluck('name')->all());
    }

    public function test_owner_can_import_a_csv_without_confirmation_when_the_menu_has_no_data(): void
    {
        $user = User::factory()->create();
        $menu = $user->menuGachas()->create(['name' => 'ランチ']);

        $this->actingAs($user)->post(route('menu-gachas.items.import', ['id' => $menu->getKey()]), [
            'csv_file' => UploadedFile::fake()->createWithContent('menu.csv', "menu,price\nカレー,100\n"),
        ])->assertRedirect(route('menu-gachas.show', ['id' => $menu->getKey(), 'tab' => 'edit']));

        $this->assertDatabaseHas('menu_gacha_items', [
            'menu_gacha_id' => $menu->getKey(),
            'item_name' => 'カレー',
            'price' => 100,
        ]);
        $this->assertDatabaseCount('menu_gacha_flags', 0);
    }

    public function test_import_requires_confirmation_when_existing_menu_data_would_be_replaced(): void
    {
        $user = User::factory()->create();
        $menu = $user->menuGachas()->create(['name' => 'ランチ']);
        $existingItem = $menu->items()->create(['item_name' => 'カレー', 'price' => 800]);
        $menu->flags()->create(['name' => '学割']);

        $this->actingAs($user)->post(route('menu-gachas.items.import', ['id' => $menu->getKey()]), [
            'csv_file' => UploadedFile::fake()->createWithContent('menu.csv', "menu,price\nうどん,500\n"),
        ])->assertSessionHasErrors('csv_file');

        $this->assertDatabaseHas('menu_gacha_items', [
            'id' => $existingItem->getKey(),
            'item_name' => 'カレー',
            'price' => 800,
        ]);
        $this->assertDatabaseHas('menu_gacha_flags', ['menu_gacha_id' => $menu->getKey(), 'name' => '学割']);
    }

    public function test_invalid_csv_does_not_change_existing_menu_data(): void
    {
        $user = User::factory()->create();
        $menu = $user->menuGachas()->create(['name' => 'ランチ']);
        $existingItem = $menu->items()->create(['item_name' => 'カレー', 'price' => 800]);
        $existingFlag = $menu->flags()->create(['name' => '学割']);
        $existingItem->flags()->attach($existingFlag);

        $this->actingAs($user)->post(route('menu-gachas.items.import', ['id' => $menu->getKey()]), [
            'csv_file' => UploadedFile::fake()->createWithContent('menu.csv', "menu,price,学割\nうどん,500,2\n"),
            'confirmed' => '1',
        ])->assertSessionHasErrors('csv_file');

        $this->assertDatabaseHas('menu_gacha_items', [
            'id' => $existingItem->getKey(),
            'item_name' => 'カレー',
            'price' => 800,
        ]);
        $this->assertDatabaseHas('menu_gacha_flags', ['id' => $existingFlag->getKey(), 'name' => '学割']);
        $this->assertDatabaseHas('menu_gacha_flag_menu_gacha_item', [
            'menu_gacha_item_id' => $existingItem->getKey(),
            'menu_gacha_flag_id' => $existingFlag->getKey(),
        ]);
    }

    public function test_csv_without_menu_rows_does_not_clear_existing_menu_data(): void
    {
        $user = User::factory()->create();
        $menu = $user->menuGachas()->create(['name' => 'ランチ']);
        $existingItem = $menu->items()->create(['item_name' => 'カレー', 'price' => 800]);

        $this->actingAs($user)->post(route('menu-gachas.items.import', ['id' => $menu->getKey()]), [
            'csv_file' => UploadedFile::fake()->createWithContent('menu.csv', "menu,price\n\n"),
            'confirmed' => '1',
        ])->assertSessionHasErrors('csv_file');

        $this->assertDatabaseHas('menu_gacha_items', [
            'id' => $existingItem->getKey(),
            'item_name' => 'カレー',
            'price' => 800,
        ]);
    }

    public function test_duplicate_flag_names_are_rejected_without_creating_data(): void
    {
        $user = User::factory()->create();
        $menu = $user->menuGachas()->create(['name' => 'ランチ']);

        $this->actingAs($user)->post(route('menu-gachas.items.import', ['id' => $menu->getKey()]), [
            'csv_file' => UploadedFile::fake()->createWithContent(
                'menu.csv',
                "menu,price,学割,学割\nカレー,100,1,0\n",
            ),
        ])->assertSessionHasErrors('csv_file');

        $this->assertDatabaseCount('menu_gacha_items', 0);
        $this->assertDatabaseCount('menu_gacha_flags', 0);
    }

    public function test_owner_can_import_a_shift_jis_csv_file(): void
    {
        $user = User::factory()->create();
        $menu = $user->menuGachas()->create(['name' => 'ランチ']);
        $csv = mb_convert_encoding("menu,price,学割\nカレー,100,1\n", 'SJIS-win', 'UTF-8');

        $this->actingAs($user)->post(route('menu-gachas.items.import', ['id' => $menu->getKey()]), [
            'csv_file' => UploadedFile::fake()->createWithContent('menu.csv', $csv),
        ])->assertRedirect(route('menu-gachas.show', ['id' => $menu->getKey(), 'tab' => 'edit']));

        $this->assertDatabaseHas('menu_gacha_items', [
            'menu_gacha_id' => $menu->getKey(),
            'item_name' => 'カレー',
            'price' => 100,
        ]);
        $this->assertDatabaseHas('menu_gacha_flags', ['menu_gacha_id' => $menu->getKey(), 'name' => '学割']);
    }

    public function test_another_user_cannot_import_a_csv_into_someone_elses_menu(): void
    {
        $owner = User::factory()->create();
        $menu = $owner->menuGachas()->create(['name' => 'ランチ']);
        $otherUser = User::factory()->create();

        $this->actingAs($otherUser)->post(route('menu-gachas.items.import', ['id' => $menu->getKey()]), [
            'csv_file' => UploadedFile::fake()->createWithContent('menu.csv', "menu,price\nカレー,100\n"),
        ])->assertNotFound();

        $this->assertDatabaseCount('menu_gacha_items', 0);
    }

    public function test_guests_cannot_import_a_csv_file(): void
    {
        $user = User::factory()->create();
        $menu = $user->menuGachas()->create(['name' => 'ランチ']);

        $this->post(route('menu-gachas.items.import', ['id' => $menu->getKey()]), [
            'csv_file' => UploadedFile::fake()->createWithContent('menu.csv', "menu,price\nカレー,100\n"),
        ])->assertRedirect(route('login'));

        $this->assertDatabaseCount('menu_gacha_items', 0);
    }

    public function test_edit_screen_shows_the_csv_upload_and_replacement_confirmation_modal(): void
    {
        $user = User::factory()->create();
        $menu = $user->menuGachas()->create(['name' => 'ランチ']);
        $menu->items()->create(['item_name' => 'カレー', 'price' => 800]);
        $menu->flags()->create(['name' => '学割']);

        $this->actingAs($user)->get(route('menu-gachas.show', ['id' => $menu->getKey(), 'tab' => 'edit']))
            ->assertSee('id="menu-gacha-csv-import-form"', false)
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('id="csv-import-confirmation-modal"', false)
            ->assertSee('登録済みの食事1件とフラグ1件がすべて置き換わり、未保存の変更も破棄されます。');
    }
}
