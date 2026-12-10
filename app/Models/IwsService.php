<?php

namespace App\Models;

use App\Support\Iws\IwsRequestBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An Oracle Utilities Inbound Web Service (F1_IWS_SVC.IN_SVC_NAME).
 *
 * url_style decides how the service's computed URL is built:
 *  - rest_v2 : {baseUrl}/rest/apis/{owner_uri}/{resource_category_uri}/{uri_component}
 *  - rest_v1 : {baseUrl}/rest/ouaf/api/iws/{IN_SVC_NAME}
 *  - soap    : {baseUrl}/webservices/{IN_SVC_NAME}
 *  - custom  : {baseUrl}/{custom_path}
 *
 * @property int $id
 * @property string $in_svc_name
 * @property string|null $description
 * @property string $web_service_class
 * @property string $url_style
 * @property string|null $owner_uri
 * @property string|null $resource_category_uri
 * @property string|null $uri_component
 * @property string|null $custom_path
 * @property string|null $notes
 */
class IwsService extends Model
{
    public const URL_STYLES = ['rest_v2', 'rest_v1', 'soap', 'custom'];

    protected $fillable = [
        'in_svc_name',
        'description',
        'web_service_class',
        'url_style',
        'owner_uri',
        'resource_category_uri',
        'uri_component',
        'custom_path',
        'notes',
    ];

    /** @return HasMany<IwsTestCase, $this> */
    public function testCases(): HasMany
    {
        return $this->hasMany(IwsTestCase::class)->orderBy('order')->orderBy('name');
    }

    /**
     * Path after {{baseUrl}}, still containing any {{variables}}.
     */
    public function computedPath(): string
    {
        return IwsRequestBuilder::servicePath($this->attributesToArray());
    }
}
