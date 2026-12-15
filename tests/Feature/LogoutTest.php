<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use phpseclib3\Crypt\RSA;

// تسجيل الخروج يُبطل رمز الجهاز على الخادم، فلا يُقبل بعدها. رموز حقيقية من /api/login، لا Passport::actingAs.

beforeEach(function () {
    // مفتاحان للاختبار وحده، فلا تُقرأ مفاتيح المحل من storage. يُولَّدان مرة واحدة لكل الملف
    static $keys = null;
    if ($keys === null) {
        $private = RSA::createKey(2048);
        $keys = [(string) $private, (string) $private->getPublicKey()];
    }
    config(['passport.private_key' => $keys[0], 'passport.public_key' => $keys[1]]);
    app(ClientRepository::class)->createPersonalAccessGrantClient('Test personal access client');

    $this->user = User::factory()->create(['email' => 'cashier@example.test']);

    // كل طلب كأنه من متصفح جديد: لا يبقى في الذاكرة مستخدم الطلب السابق ولا حارسه (auth:api يجعل api الحارس الافتراضي)
    $this->fresh = function () {
        app('auth')->forgetGuards();
        app('auth')->shouldUse('web');
        $this->flushHeaders();
    };

    $this->login = function () {
        ($this->fresh)();

        return $this->postJson('/api/login', ['email' => 'cashier@example.test', 'password' => 'password'])->assertOk()->json('token');
    };

    $this->as = function (string $token) {
        ($this->fresh)();

        return $this->withToken($token);
    };
});

it('ends the session on the server: the same token is refused afterwards', function () {
    $token = ($this->login)();
    ($this->as)($token)->getJson('/api/get_customers')->assertOk();

    ($this->as)($token)->postJson('/api/logout')
        ->assertOk()
        ->assertExactJson(['code' => 200, 'message' => 'تم تسجيل الخروج', 'errors' => [], 'result' => [], 'token' => null, 'count' => -1]);

    ($this->as)($token)->getJson('/api/get_customers')->assertUnauthorized();
    ($this->as)($token)->postJson('/api/add_payment', ['id' => 'x', 'amount_paid' => 1])->assertUnauthorized();
    ($this->as)($token)->postJson('/api/logout')->assertUnauthorized();

    expect(DB::table('oauth_access_tokens')->where('user_id', $this->user->id)->pluck('revoked')->map(fn ($revoked) => (bool) $revoked)->all())
        ->toBe([true]);
});

it('leaves the other devices of the same cashier signed in', function () {
    $counter = ($this->login)();
    $phone = ($this->login)();

    ($this->as)($counter)->postJson('/api/logout')->assertOk();

    ($this->as)($counter)->getJson('/api/get_customers')->assertUnauthorized();
    ($this->as)($phone)->getJson('/api/get_customers')->assertOk();
});

it('lets the cashier sign in again after signing out', function () {
    ($this->as)(($this->login)())->postJson('/api/logout')->assertOk();

    ($this->as)(($this->login)())->getJson('/api/get_customers')->assertOk();
});

it('answers 401 to a guest or a made-up token', function () {
    $this->postJson('/api/logout')->assertUnauthorized();
    ($this->as)('not-a-token')->postJson('/api/logout')->assertUnauthorized();
});

it('answers 200 to a session without a stored token, as in the other tests', function () {
    Passport::actingAs($this->user);

    $this->postJson('/api/logout')->assertOk()->assertJsonPath('message', 'تم تسجيل الخروج');
});
