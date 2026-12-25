<?php

namespace App\Http\Requests\Api\V1\Cashier;

use Illuminate\Foundation\Http\FormRequest;

class BroadcastAuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The patterns stop values that would otherwise make the broadcaster or
     * `RestaurantChannel::join()` throw a 500.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'socket_id' => ['required', 'string', 'regex:/\A\d+\.\d+\z/'],
            'channel_name' => ['required', 'string', 'regex:/\Aprivate-restaurant\.\d{1,18}\z/'],
        ];
    }
}
