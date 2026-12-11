<?php

namespace Tests\Feature;

use App\Enums\MembershipRole;
use App\Enums\ProductType;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Company;
use App\Models\Membership;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontFooterSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_owner_and_admin_can_save_storefront_settings_and_footer_updates_automatically(): void
    {
        [$company, $branch] = $this->createStorefrontTenant('Pizzería Norte', '+591 4 4410000', 'Av. América #450');
        $owner = $this->member($company, MembershipRole::Owner);
        $this->configureDefaultStorefront($company, $branch);

        config()->set('storefront.location', [
            'hours' => [
                ['days' => 'Martes a domingo', 'time' => '18:00 - 23:00'],
            ],
            'map_url' => 'https://maps.google.com/?q=-17.3769,-66.1771',
            'delivery_note' => null,
        ]);

        $this->actingInContext($owner, $company, $branch)
            ->get(route('settings.edit'))
            ->assertOk()
            ->assertSee('Configuración de tienda online')
            ->assertSee('Vista previa · Footer tienda');

        $this->actingInContext($owner, $company, $branch)
            ->put(route('settings.storefront.update'), [
                'commercial_description' => 'Horno artesanal con masa fermentada lentamente.',
                'contact_phone' => '+591 4 4455667',
                'contact_email' => 'pedidos@pizzerianorte.bo',
                'whatsapp_enabled' => '1',
                'whatsapp_number' => '+591 70712345',
                'instagram_enabled' => '1',
                'instagram_url' => 'https://www.instagram.com/pizzerianorte',
                'facebook_enabled' => '1',
                'facebook_url' => 'https://www.facebook.com/pizzerianorte',
                'tiktok_enabled' => '1',
                'tiktok_url' => 'https://www.tiktok.com/@pizzerianorte',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $year = (string) now()->year;

        $this->get(route('storefront.home'))
            ->assertOk()
            ->assertSee('Pizzería Norte')
            ->assertSee('Horno artesanal con masa fermentada lentamente.')
            ->assertSee($branch->name)
            ->assertSee('Av. América #450')
            ->assertSee('Martes a domingo:')
            ->assertSee('18:00 - 23:00')
            ->assertSee('https://maps.google.com/?q=-17.3769,-66.1771', false)
            ->assertSee('Abrir en Google Maps')
            ->assertSee('tel:+59144455667', false)
            ->assertSee('+591 4 4455667')
            ->assertSee('https://wa.me/59170712345', false)
            ->assertSee('+591 70712345')
            ->assertSee('mailto:pedidos@pizzerianorte.bo', false)
            ->assertSee('https://www.instagram.com/pizzerianorte', false)
            ->assertSee('https://www.facebook.com/pizzerianorte', false)
            ->assertSee('https://www.tiktok.com/@pizzerianorte', false)
            ->assertSee('target="_blank" rel="noopener noreferrer"', false)
            ->assertSee("© {$year} Pizzería Norte. Todos los derechos reservados.")
            ->assertSee('href="'.route('storefront.menu').'">Carta</a>', false)
            ->assertSee('href="'.route('storefront.promotions').'">Promociones</a>', false)
            ->assertSee('href="'.route('storefront.location').'">Ubicación</a>', false)
            ->assertDontSee('Contacto pendiente de configuración')
            ->assertDontSee('Configura tus redes sociales desde administración');
    }

    public function test_individual_toggles_and_missing_fields_hide_buttons_and_eliminate_pending_contact_notice(): void
    {
        [$company, $branch] = $this->createStorefrontTenant('Horno Sur', null, null);
        $company->update(['email' => null, 'phone' => null]);
        $branch->update(['phone' => null, 'address' => null]);
        config()->set('storefront.delivery.branches', []);
        config()->set('storefront.location', ['hours' => [], 'map_url' => null, 'delivery_note' => null]);

        $admin = $this->member($company, MembershipRole::Admin);
        $this->configureDefaultStorefront($company, $branch);

        // Unconfigured initial state: no pending contact placeholder, no social bar, no invented hours/map
        $this->get(route('storefront.home'))
            ->assertOk()
            ->assertDontSee('Contacto pendiente de configuración')
            ->assertDontSee('Configura tus redes sociales desde administración')
            ->assertDontSee('Síguenos en')
            ->assertDontSee('Abrir en Google Maps');

        // Enable only Instagram; keep Facebook, TikTok, and WhatsApp disabled even with saved URLs
        $this->actingInContext($admin, $company, $branch)
            ->put(route('settings.storefront.update'), [
                'commercial_description' => '',
                'contact_phone' => '',
                'contact_email' => '',
                'whatsapp_enabled' => '0',
                'whatsapp_number' => '+591 70099887',
                'instagram_enabled' => '1',
                'instagram_url' => 'https://www.instagram.com/hornosur',
                'facebook_enabled' => '0',
                'facebook_url' => 'https://www.facebook.com/hornosur',
                'tiktok_enabled' => '0',
                'tiktok_url' => 'https://www.tiktok.com/@hornosur',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->get(route('storefront.home'))
            ->assertOk()
            ->assertSee('https://www.instagram.com/hornosur', false)
            ->assertDontSee('https://www.facebook.com/hornosur', false)
            ->assertDontSee('https://www.tiktok.com/@hornosur', false)
            ->assertDontSee('https://wa.me/59170099887', false)
            ->assertDontSee('Pedidos y contacto')
            ->assertDontSee('Contacto pendiente de configuración');
    }

    public function test_multitenant_and_branch_isolation_prevents_leaking_social_or_contact_data(): void
    {
        [$companyA, $branchA1] = $this->createStorefrontTenant('Empresa Alfa', '+591 4 4111111', 'Calle Alfa #10');
        $branchA2 = Branch::factory()->for($companyA)->create([
            'name' => 'Alfa Sucursal Este',
            'address' => 'Av. Este #99',
            'phone' => '+591 4 4222222',
        ]);
        $ownerA = $this->member($companyA, MembershipRole::Owner);

        [$companyB, $branchB] = $this->createStorefrontTenant('Empresa Beta', '+591 4 4999999', 'Calle Beta #20');
        $companyB->update(['email' => null]);

        $this->actingInContext($ownerA, $companyA, $branchA1)
            ->put(route('settings.storefront.update'), [
                'commercial_description' => 'Descripción exclusiva de Alfa.',
                'contact_phone' => '+591 4 4110000',
                'contact_email' => 'hola@alfa.bo',
                'whatsapp_enabled' => '1',
                'whatsapp_number' => '+591 71111111',
                'instagram_enabled' => '1',
                'instagram_url' => 'https://www.instagram.com/empresa_alfa',
                'facebook_enabled' => '1',
                'facebook_url' => 'https://www.facebook.com/empresa_alfa',
                'tiktok_enabled' => '0',
                'tiktok_url' => '',
            ])
            ->assertSessionHasNoErrors();

        // Tenant B storefront must never display Tenant A description, emails, phones, hours, or social links
        $this->configureDefaultStorefront($companyB, $branchB);
        config()->set('storefront.location', [
            'hours' => [['days' => 'Lunes', 'time' => '12:00 - 20:00']],
            'map_url' => null,
        ]);
        config()->set('storefront.default', [
            'company_id' => $companyA->id,
            'branch_id' => $branchA1->id,
        ]);
        config()->set('storefront.domains', [
            'beta.tienda.test' => [
                'company_id' => $companyB->id,
                'branch_id' => $branchB->id,
            ],
        ]);
        config()->set('storefront.visibility', [
            'category_names' => [],
            'category_ulids' => Category::query()->pluck('ulid')->all(),
            'product_names' => [],
            'product_ulids' => [],
        ]);

        $this->get('http://beta.tienda.test/tienda')
            ->assertOk()
            ->assertSee('Empresa Beta')
            ->assertSee('Calle Beta #20')
            ->assertSee('+591 4 4999999')
            ->assertDontSee('Descripción exclusiva de Alfa.')
            ->assertDontSee('hola@alfa.bo')
            ->assertDontSee('71111111')
            ->assertDontSee('empresa_alfa')
            ->assertDontSee('12:00 - 20:00');

        // Branch A2 of Company A keeps its own branch name, address, and branch phone
        config()->set('storefront.domains', [
            'alfa-este.tienda.test' => [
                'company_id' => $companyA->id,
                'branch_id' => $branchA2->id,
            ],
        ]);

        $this->get('http://alfa-este.tienda.test/tienda')
            ->assertOk()
            ->assertSee('Alfa Sucursal Este')
            ->assertSee('Av. Este #99')
            ->assertSee('+591 4 4222222')
            ->assertDontSee('+591 4 4110000')
            ->assertSee('https://www.instagram.com/empresa_alfa', false);
    }

    public function test_permissions_and_backend_validation_protect_storefront_settings(): void
    {
        [$company, $branch] = $this->createStorefrontTenant('Pizzería Segura', '+591 4 4333333', 'Av. Central #1');
        $owner = $this->member($company, MembershipRole::Owner);
        $cashier = $this->member($company, MembershipRole::Cashier);
        $kitchen = $this->member($company, MembershipRole::Kitchen);

        foreach ([$cashier, $kitchen] as $unauthorizedUser) {
            $this->actingInContext($unauthorizedUser, $company, $branch)
                ->put(route('settings.storefront.update'), [
                    'whatsapp_enabled' => '0',
                    'facebook_enabled' => '1',
                    'facebook_url' => 'https://www.facebook.com/intento',
                    'instagram_enabled' => '0',
                    'tiktok_enabled' => '0',
                ])
                ->assertForbidden();
        }

        $this->assertNull($company->fresh()->storefront_settings);

        // Invalid schemes, malformed phones, missing required URL when enabled, and bad email are rejected
        $this->actingInContext($owner, $company, $branch)
            ->from(route('settings.edit'))
            ->put(route('settings.storefront.update'), [
                'commercial_description' => str_repeat('A', 350),
                'contact_phone' => 'telefono-invalido',
                'contact_email' => 'correo-invalido',
                'whatsapp_enabled' => '1',
                'whatsapp_number' => '1234',
                'instagram_enabled' => '1',
                'instagram_url' => 'javascript:alert(1)',
                'facebook_enabled' => '1',
                'facebook_url' => '',
                'tiktok_enabled' => '1',
                'tiktok_url' => 'ftp://files.example.com/profile',
            ])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHasErrors([
                'commercial_description',
                'contact_phone',
                'contact_email',
                'whatsapp_number',
                'instagram_url',
                'facebook_url',
                'tiktok_url',
            ]);

        $this->assertNull($company->fresh()->storefront_settings);
    }

    public function test_header_hides_location_button_while_preserving_menu_cart_and_footer_location(): void
    {
        [$company, $branch] = $this->createStorefrontTenant('Masa & Maña', '+591 4 4458900', 'Av. América #450');
        $this->configureDefaultStorefront($company, $branch);

        $html = $this->get(route('storefront.home'))
            ->assertOk()
            ->getContent();

        $this->assertIsString($html);
        $this->assertMatchesRegularExpression('/<header class="site-header">.*?<\/header>/s', $html);
        preg_match('/<header class="site-header">.*?<\/header>/s', $html, $headerMatch);
        $headerHtml = $headerMatch[0] ?? '';

        $this->assertStringContainsString('Carta', $headerHtml);
        $this->assertStringContainsString('data-cart-open', $headerHtml);
        $this->assertStringContainsString('data-category-bar', $headerHtml);
        $this->assertStringNotContainsString('Ubicación', $headerHtml);
        $this->assertStringNotContainsString(route('storefront.location'), $headerHtml);

        // Footer and dedicated location route remain available
        $this->assertStringContainsString('href="'.route('storefront.location').'">Ubicación</a>', $html);
        $this->get(route('storefront.location'))->assertOk();
    }

    public function test_confirmed_order_whatsapp_endpoint_builds_dynamic_prefilled_link_for_paid_delivery_and_pickup_only(): void
    {
        [$company, $branch, , $product] = $this->createStorefrontTenant('Masa & Maña', '+591 57718695', 'Av. América #450');
        $owner = $this->member($company, MembershipRole::Owner);
        $this->configureDefaultStorefront($company, $branch);
        config()->set('storefront.demo_mode', false);
        config()->set('storefront.delivery_payment_preparation_enabled', true);
        config()->set('storefront.online_dynamic_qr_enabled', true);

        // Configure online store WhatsApp number from administration (+591 57718695)
        $this->actingInContext($owner, $company, $branch)
            ->put(route('settings.storefront.update'), [
                'commercial_description' => 'Pizza artesanal.',
                'contact_phone' => '+591 57718695',
                'contact_email' => '',
                'whatsapp_enabled' => '1',
                'whatsapp_number' => '+591 57718695',
                'instagram_enabled' => '0',
                'facebook_enabled' => '0',
                'tiktok_enabled' => '0',
            ])
            ->assertSessionHasNoErrors();

        // Confirm confirmation view renders the exact required WhatsApp notice & button markup
        $this->get(route('storefront.checkout.confirmation'))
            ->assertOk()
            ->assertSee('¿Necesitas coordinar algún detalle de tu pedido? Comunícate directamente con nosotros por WhatsApp.')
            ->assertSee('Contactar a la pizzería')
            ->assertSee('data-confirmed-whatsapp-btn', false);

        [$deliveryKey, $cookieName, $cookieValue] = $this->seedVerifiedQrOperation(
            $company,
            $branch,
            $owner,
            $product,
            paid: true,
            fulfillment: 'delivery',
            operationalNumber: 916,
            subtotal: '99.00',
            deliveryAmount: '15.00',
            total: '114.00',
            notes: 'Portón negro, tocar timbre 2'
        );

        $response = $this->withCredentials()
            ->withCookie($cookieName, $cookieValue)
            ->postJson(route('storefront.confirmation.whatsapp'), [
                'idempotency_key' => $deliveryKey,
            ])
            ->assertOk()
            ->assertJsonPath('available', true);

        $waUrl = (string) $response->json('whatsapp_url');
        $this->assertStringStartsWith('https://wa.me/59157718695?text=', $waUrl);
        $decodedText = rawurldecode((string) parse_url($waUrl, PHP_URL_QUERY));
        $decodedText = substr($decodedText, strlen('text='));

        $this->assertStringContainsString('🍕 ¡Hola, Masa & Maña!', $decodedText);
        $this->assertStringContainsString('🧾 Pedido: #000916', $decodedText);
        $this->assertStringContainsString('✅ Estado: Pago confirmado', $decodedText);
        $this->assertStringContainsString('💳 Método: QR', $decodedText);
        $this->assertStringContainsString('💰 Total pagado: Bs 114.00', $decodedText);
        $this->assertStringContainsString('🛵 Entrega: Delivery', $decodedText);
        $this->assertStringContainsString('1 × PROMO 3 (Mediana) — Sabores: 1/2 Pepperoni / 1/2 Hawaiana; Extras: Extra queso; Sin cebolla: Bs 99.00', $decodedText);
        $this->assertStringContainsString('• Envío: Bs 15.00', $decodedText);
        $this->assertStringContainsString('📝 Observaciones: Portón negro, tocar timbre 2', $decodedText);
        $this->assertStringContainsString('Quisiera coordinar la entrega de mi pedido. ¡Gracias!', $decodedText);

        // Security: never leak tokens, idempotency keys, credentials, or bank references
        $this->assertStringNotContainsString($deliveryKey, $waUrl);
        $this->assertStringNotContainsString('bank-sensitive-ref-999', $waUrl);
        $this->assertStringNotContainsString($cookieValue, $waUrl);

        // Pickup order adapts message for pickup and omits delivery line
        [$pickupKey, $pickupCookieName, $pickupCookieVal] = $this->seedVerifiedQrOperation(
            $company,
            $branch,
            $owner,
            $product,
            paid: true,
            fulfillment: 'pickup',
            operationalNumber: 917,
            subtotal: '99.00',
            deliveryAmount: '0.00',
            total: '99.00',
            notes: null
        );

        $pickupRes = $this->withCredentials()
            ->withCookie($pickupCookieName, $pickupCookieVal)
            ->postJson(route('storefront.confirmation.whatsapp'), [
                'idempotency_key' => $pickupKey,
            ])
            ->assertOk();

        $pickupText = substr(rawurldecode((string) parse_url((string) $pickupRes->json('whatsapp_url'), PHP_URL_QUERY)), strlen('text='));
        $this->assertStringContainsString('🏪 Entrega: Recojo en local', $pickupText);
        $this->assertStringNotContainsString('• Envío:', $pickupText);
        $this->assertStringContainsString('Quisiera coordinar el recojo de mi pedido en el local. ¡Gracias!', $pickupText);

        // Updating number in admin reflects immediately without hardcoding
        $this->actingInContext($owner, $company, $branch)
            ->put(route('settings.storefront.update'), [
                'whatsapp_enabled' => '1',
                'whatsapp_number' => '+591 70799888',
                'instagram_enabled' => '0',
                'facebook_enabled' => '0',
                'tiktok_enabled' => '0',
            ])
            ->assertSessionHasNoErrors();

        $updatedRes = $this->withCredentials()
            ->withCookie($pickupCookieName, $pickupCookieVal)
            ->postJson(route('storefront.confirmation.whatsapp'), [
                'idempotency_key' => $pickupKey,
            ])
            ->assertOk();
        $this->assertStringStartsWith('https://wa.me/59170799888?text=', (string) $updatedRes->json('whatsapp_url'));

        // Unpaid / pending order MUST be rejected (404) and never expose a confirmation link
        [$pendingKey, $pendingCookieName, $pendingCookieVal] = $this->seedVerifiedQrOperation(
            $company,
            $branch,
            $owner,
            $product,
            paid: false,
            fulfillment: 'delivery',
            operationalNumber: 918,
            subtotal: '55.00',
            deliveryAmount: '10.00',
            total: '65.00',
            notes: null
        );

        $ordersBefore = \Illuminate\Support\Facades\DB::table('orders')->count();
        $intentsBefore = \Illuminate\Support\Facades\DB::table('dynamic_qr_intents')->count();

        $this->withCredentials()
            ->withCookie($pendingCookieName, $pendingCookieVal)
            ->postJson(route('storefront.confirmation.whatsapp'), [
                'idempotency_key' => $pendingKey,
            ])
            ->assertNotFound();

        // Browser query parameter spoofing (?paid=1) is rejected (422)
        $this->withCredentials()
            ->withCookie($cookieName, $cookieValue)
            ->postJson(route('storefront.confirmation.whatsapp').'?paid=1', [
                'idempotency_key' => $deliveryKey,
            ])
            ->assertStatus(422);

        // Zero new orders or QR intents created
        $this->assertSame($ordersBefore, \Illuminate\Support\Facades\DB::table('orders')->count());
        $this->assertSame($intentsBefore, \Illuminate\Support\Facades\DB::table('dynamic_qr_intents')->count());
    }

    /**
     * @return array{string, string, string}
     */
    private function seedVerifiedQrOperation(
        Company $company,
        Branch $branch,
        User $cashier,
        Product $product,
        bool $paid,
        string $fulfillment,
        int $operationalNumber,
        string $subtotal,
        string $deliveryAmount,
        string $total,
        ?string $notes
    ): array {
        $publicId = (string) \Illuminate\Support\Str::uuid();
        $secret = bin2hex(random_bytes(32));
        $guardId = \Illuminate\Support\Facades\DB::table('online_checkout_guards')->insertGetId([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'session_digest' => bin2hex(random_bytes(32)),
            'public_id' => $publicId,
            'capability_hash' => hash('sha256', $secret),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $scopedName = 'online_checkout_capability_'.$company->id.'_'.$branch->id;
        $cookieValue = $publicId.'.'.$secret;

        $sysRow = \Illuminate\Support\Facades\DB::table('online_system_identities')
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->first();
        if (! $sysRow) {
            $sysUser = User::factory()->create();
            \Illuminate\Support\Facades\DB::table('online_system_identities')->insert([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'user_id' => $sysUser->id,
                'created_at' => now(),
            ]);
            $systemUserId = $sysUser->id;
        } else {
            $systemUserId = $sysRow->user_id;
        }

        $register = \App\Models\CashRegister::query()->firstOrCreate(
            ['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja Test'],
            ['is_active' => true]
        );
        $cashSession = \App\Models\CashSession::query()->firstOrCreate(
            ['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => 'open'],
            [
                'cash_register_id' => $register->id,
                'active_cash_register_id' => $register->id,
                'opened_by' => $cashier->id,
                'opening_amount' => '100.00',
                'opened_at' => now(),
            ]
        );
        $bankSetting = \App\Models\BankQrSetting::query()->firstOrCreate(
            ['company_id' => $company->id, 'active_scope' => $company->id.':company'],
            ['credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake']]
        );

        $posOrder = \App\Models\Order::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'order_number' => $operationalNumber,
            'operational_number' => $operationalNumber,
            'type' => \App\Enums\OrderType::Takeaway,
            'status' => $paid ? \App\Enums\OrderStatus::Paid : \App\Enums\OrderStatus::ReadyForPayment,
            'customer_name' => 'Cliente Prueba',
            'customer_phone' => '+591 70011223',
            'subtotal' => $subtotal,
            'total' => $total,
            'opened_at' => now(),
            'closed_at' => $paid ? now() : null,
            'created_by' => $systemUserId,
        ]);

        $key = (string) \Illuminate\Support\Str::uuid();
        $onlineRequest = \App\Models\OnlineOrderRequest::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'pos_order_id' => $posOrder->id,
            'preparation_cash_session_id' => $cashSession->id,
            'checkout_guard_id' => $guardId,
            'idempotency_key' => $key,
            'request_hash' => hash('sha256', $key),
            'is_fence' => false,
            'status' => $paid ? 'paid' : 'payment_preparation',
            'fulfillment' => $fulfillment,
            'customer_name' => 'Cliente Prueba',
            'customer_phone' => '+591 70011223',
            'delivery_address' => $fulfillment === 'delivery' ? 'Av. América #100' : null,
            'delivery_reference' => $fulfillment === 'delivery' ? 'Portón negro' : null,
            'subtotal' => $subtotal,
            'delivery_amount' => $deliveryAmount,
            'total' => $total,
            'notes' => $notes,
        ]);

        $variant = $product->variants()->firstOrFail();
        \App\Models\OnlineOrderRequestItem::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'online_order_request_id' => $onlineRequest->id,
            'product_variant_id' => $variant->id,
            'product_name' => 'PROMO 3',
            'variant_name' => 'Mediana',
            'quantity' => 1,
            'unit_price' => $subtotal,
            'subtotal' => $subtotal,
            'was_promotion' => false,
            'configuration' => [
                'commercial' => [
                    'type' => 'pizza',
                    'snapshot' => [
                        'sections' => [
                            ['fraction' => '1/2', 'product' => 'Pepperoni'],
                            ['fraction' => '1/2', 'product' => 'Hawaiana'],
                        ],
                        'modifiers' => [
                            ['type' => 'add', 'name' => 'Extra queso', 'price_delta' => '6.00'],
                            ['type' => 'remove', 'name' => 'Sin cebolla'],
                        ],
                    ],
                ],
            ],
        ]);

        $paymentId = null;
        if ($paid) {
            $payment = \App\Models\Payment::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'order_id' => $posOrder->id,
                'cash_session_id' => $cashSession->id,
                'method' => \App\Enums\PaymentMethod::Qr,
                'status' => \App\Enums\PaymentStatus::Completed,
                'amount' => $total,
                'received_amount' => $total,
                'change_amount' => '0.00',
                'reference' => 'bank-sensitive-ref-999',
                'paid_at' => now(),
                'received_by' => $systemUserId,
                'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            ]);
            $paymentId = $payment->id;
        }

        $intent = \App\Models\DynamicQrIntent::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'order_id' => $posOrder->id,
            'active_order_id' => $paid ? null : $posOrder->id,
            'cash_session_id' => $cashSession->id,
            'user_id' => $systemUserId,
            'bank_qr_setting_id' => $bankSetting->id,
            'payment_id' => $paymentId,
            'active_checkout_guard_id' => $paid ? null : $guardId,
            'amount' => $total,
            'currency' => 'BOB',
            'commercial_reference' => 'REF-'.$operationalNumber,
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'status' => $paid ? \App\Enums\DynamicQrStatus::Paid : \App\Enums\DynamicQrStatus::Pending,
            'bank_qr_id' => 'bank-sensitive-ref-'.$operationalNumber,
            'expires_at' => now()->addMinutes(10),
            'confirmed_at' => $paid ? now() : null,
        ]);
        $intentId = $intent->id;

        \Illuminate\Support\Facades\DB::table('online_qr_operations')->insert([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'online_order_request_id' => $onlineRequest->id,
            'pos_order_id' => $posOrder->id,
            'cash_session_id' => $cashSession->id,
            'original_cashier_id' => $cashier->id,
            'system_user_id' => $systemUserId,
            'status' => $paid ? 'paid' : 'pending',
            'dynamic_qr_intent_id' => $intentId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$key, $scopedName, $cookieValue];
    }

    /**
     * @return array{Company, Branch, Category, Product}
     */
    private function createStorefrontTenant(string $companyName, ?string $phone, ?string $address): array
    {
        $company = Company::factory()->create([
            'name' => $companyName,
            'phone' => $phone,
            'email' => null,
        ]);
        $branch = Branch::factory()->for($company)->create([
            'name' => $companyName.' Central',
            'address' => $address,
            'phone' => $phone,
        ]);
        $category = Category::factory()->for($company)->create([
            'name' => 'Pizzas con maña',
            'sort_order' => 1,
        ]);
        $product = Product::factory()->for($category)->create([
            'name' => 'Pizza de la casa '.$company->id,
            'type' => ProductType::Pizza,
            'description' => 'Ingredientes frescos.',
        ]);
        ProductVariant::factory()->for($product)->create([
            'name' => 'Mediana',
            'size_key' => 'mediana',
            'price' => '55.00',
        ]);

        return [$company, $branch, $category, $product];
    }

    private function configureDefaultStorefront(Company $company, Branch $branch): void
    {
        config()->set('storefront.default', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
        ]);
        config()->set('storefront.visibility', [
            'category_names' => [],
            'category_ulids' => Category::query()->forCompany($company)->pluck('ulid')->all(),
            'product_names' => [],
            'product_ulids' => [],
        ]);
    }

    private function member(Company $company, MembershipRole $role): User
    {
        $user = User::factory()->create();
        Membership::factory()->for($company)->for($user)->create(['role' => $role]);

        return $user;
    }

    private function actingInContext(User $user, Company $company, Branch $branch): static
    {
        return $this->actingAs($user)->withSession([
            'active_company_id' => $company->id,
            'active_branch_id' => $branch->id,
        ]);
    }
}
