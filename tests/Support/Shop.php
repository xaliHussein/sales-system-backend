<?php

namespace Tests\Support;

use App\Models\DebtorUsers;
use App\Models\Dozens;
use App\Models\Items;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/** بيانات محل صغير للاختبارات. */
final class Shop
{
    /** يسجّل دخول مستخدم (جديد إن لم يُمرَّر) ويعيده. */
    public static function signIn(?User $user = null): User
    {
        $user ??= User::factory()->create();
        Passport::actingAs($user);

        return $user;
    }

    /** قطعة في المخزون مع منتجها ودزينتها. */
    public static function item(User $user, int $quantity = 10, float $price = 25000, string $name = 'حذاء رياضي'): Items
    {
        $product = Product::create(['user_id' => $user->id, 'name' => $name, 'type' => 0]);
        $dozen = Dozens::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'barcode' => Str::upper(Str::random(12)),
            'color' => 'أسود',
            'total_pieces' => $quantity,
            'purchase_price' => 0,
            'selling_price' => $price,
        ]);

        return Items::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'dozen_id' => $dozen->id,
            'size' => '42',
            'quantity' => $quantity,
            'status' => $quantity > 0 ? 'available' : 'sold_out',
        ]);
    }

    /** سطر بيع كما ترسله نقطة البيع. */
    public static function variant(Items $item, int $quantity = 1, float $price = 25000): array
    {
        return [
            'id' => $item->id,
            'dozen_id' => $item->dozen_id,
            'quantity' => $quantity,
            'price' => $price,
            'discount_amount' => 0,
            'final_price' => $price,
        ];
    }

    public static function customer(array $attributes = []): DebtorUsers
    {
        return DebtorUsers::create($attributes + [
            'name' => 'أحمد علي',
            'phone' => null,
            'city' => null,
            'remaining_amount' => 0,
        ]);
    }
}
