<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateTenantSettingsRequest;
use App\Http\Resources\TenantSettingsResource;

class TenantSettingsController extends Controller
{
    public function update(UpdateTenantSettingsRequest $request)
    {
        $tenant = $request->user()->tenant;
        $tenant->update($request->validated());

        return new TenantSettingsResource($tenant);
    }
}
