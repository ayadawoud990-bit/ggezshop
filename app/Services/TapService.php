<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderProduct;
use App\Models\OrderTransaction;
use App\Models\Product;
use Gloudemans\Shoppingcart\Facades\Cart;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\DB;

class TapService
{
    public function getChargeRequest($amount, $name, $email, $number)
    {
        $client = new Client([
            'base_uri' => config('tap.base_uri'),// Base URI is used with relative requests
            'timeout' => config('tap.timeout'), // You can set any number of default request options.
        ]);

        $headers = [
            'Accept' => config('tap.accept'),
            'Authorization' => config('tap.authorization'),
        ];

        $response = $client->request('POST', 'charges', [
            'headers' => $headers,
            'form_params' => [
                'amount' => $amount,
                'currency' => 'SAR',
                'customer' => [
                        'first_name' => $name,
                        'email' => $email,
                        'phone' => ['country_code' => '966', 'number' => $number]
                    ],
                'source' => ['id' => 'src_sa.mada'],
                'redirect' => ['url' => route('checkout.charge_update')]
            ]
        ]);

        $info = json_decode($response->getBody(), true);

        return $info['transaction']['url'];
    }

    public function validateRequest(?string $id): ?Order
    {
        if (!$id) {
            return null;
        }

        $client = new Client([
            'base_uri' => 'https://api.tap.company/v2/charges/', // Base URI is used with relative requests
            'timeout' => 30.0, // You can set any number of default request options.
        ]);

        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer sk_test_XKokBfNWv6FIYuTMg5sLPjhJ'
        ];

        $response = $client->request('GET', $id, [
            'headers' => $headers,
        ]);

        $charge = json_decode((string) $response->getBody(), true);
        $totals = getNumbersOfCart();
        $expectedAmount = (int) round((float) $totals->get('total') * 100);

        if (
            !is_array($charge)
            || ($charge['id'] ?? null) !== $id
            || ($charge['status'] ?? null) !== 'CAPTURED'
            || !is_numeric($charge['amount'] ?? null)
            || (int) round((float) $charge['amount'] * 100) !== $expectedAmount
            || ($charge['currency'] ?? null) !== 'SAR'
        ) {
            return null;
        }

        $items = Cart::instance('default')->content();

        return DB::transaction(function () use ($charge, $items, $totals): Order {
            $order = Order::create([
                'ref_id' => 'ORD-' . $charge['id'],
                'user_id' => auth()->id(),
                'user_address_id' => session('saved_user_address_id'),
                'shipping_company_id' => session('saved_shipping_company_id'),
                'payment_method_id' => session('saved_payment_method_id'),
                'subtotal' => $totals->get('subtotal'),
                'discount_code' => session()->has('coupon') ? session('coupon')['code'] : null,
                'discount' => $totals->get('discount'),
                'shipping' => $totals->get('shipping'),
                'tax' => $totals->get('productTaxes'),
                'total' => $totals->get('total'),
                'currency' => $charge['currency'],
                'order_status' => Order::PAID,
            ]);

            foreach ($items as $item) {
                OrderProduct::create([
                    'order_id' => $order->id,
                    'product_id' => $item->model->id,
                    'quantity' => $item->qty,
                ]);

                $product = Product::findOrFail($item->model->id);
                $product->decrement('quantity', $item->qty);
            }

            $order->transactions()->create([
                'transaction_status' => OrderTransaction::PAID,
                'transaction_number' => $charge['id'],
                'payment_result' => 'success',
            ]);

            return $order;
        });
    }
}
