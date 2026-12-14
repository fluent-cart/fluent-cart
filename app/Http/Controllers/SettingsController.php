<?php

namespace FluentCart\App\Http\Controllers;

use FluentCart\App\Modules\MultiCurrency\Services\MultiCurrencySettings;
use FluentCart\App\App;
use FluentCart\Api\Helper;
use FluentCart\Api\Confirmation;
use FluentCart\Api\StoreSettings;
use FluentCart\Framework\Support\Arr;
use FluentCart\Framework\Http\Request\Request;
use FluentCart\App\Helpers\EditorShortCodeHelper;
use FluentCart\App\Http\Requests\FluentMetaRequest;

class SettingsController extends Controller
{
    public function getStore(Request $request, StoreSettings $storeSettings)
    {
        $data = $storeSettings->getForEditing();

        if (empty($data['company_name'])) {
            $data['company_name'] = Arr::get($data, 'store_name', '');
        }

        $tab = $request->get('settings_name');
        $currenttabFields = Arr::get($storeSettings->fields(), 'setting_tabs.schema.' . $tab);

        if (!App::isProActive()) {
            $data['show_email_footer'] = 'yes';
        }

        return [
            'settings' => $data,
            'fields'   => [
                $tab => $currenttabFields
            ]
        ];
    }

    public function saveStore(FluentMetaRequest $request, StoreSettings $storeSettings)
    {
        $storeLogo = $request->get('store_logo');
        if($storeLogo){
            $storeLogo = [
                'id'    => sanitize_text_field(Arr::get($storeLogo, 'id')),
                'url'   => sanitize_url(Arr::get($storeLogo, 'url')),
                'title' => sanitize_text_field(Arr::get($storeLogo, 'title')),
            ];
        }else{
            $storeLogo = '';
        }
        try {
//            $data = $request->getSafe($request->sanitize());
//            $data['store_logo'] = $storeLogo;
//            $data = array_merge(
//                $storeSettings->get(),
//                $data
//            );
            
            $sanitizeMap = $request->sanitize();
            $data = $request->all();
            $sanitizedData = [];


            foreach ($data as $key => $value) {
                $sanitizer = Arr::get($sanitizeMap, $key);
                if (!$sanitizer) {
                    continue;
                }
                $sanitizedData[$key] = call_user_func($sanitizer, $value);
            }

            $data = array_merge(
                $storeSettings->get(),
                $sanitizedData
            );

            // $data = Arr::get($data, 'settings', []);
            // $frontendTheme = $request->get('settings.frontend_theme');
            $frontendTheme = $request->get('frontend_theme');

            // Check if frontendTheme is an array before using it in foreach
            if (is_array($frontendTheme)) {
                foreach ($frontendTheme as $key => $value) {
                    $data['frontend_theme'][$key] = sanitize_hex_color($value);
                }
            }

            $data['require_logged_in'] = 'no';

            // The store currency is the multi-currency base currency; it is
            // locked once orders exist while multi-currency is on.
            $currencyGuard = MultiCurrencySettings::guardBaseCurrencyChange($storeSettings->get('currency'), Arr::get($data, 'currency'));
            if (is_wp_error($currencyGuard)) {
                return $this->sendError([
                    'message' => $currencyGuard->get_error_message()
                ], 423);
            }

            $saved = $storeSettings->save($data);


            return $this->sendSuccess([
                'data' => $saved
            ], 423);
        } catch (\Exception $e) {
            $this->sendError([
                'message' => $e->getMessage()
            ], 423);
        }
    }

    public function getConfirmation()
    {
        $confirmations = new Confirmation();
        return array(
            'settings' => $confirmations->get(null, [
                'confirmation_page_id' => (new StoreSettings())->getReceiptPageId()
            ]),
            'fields'   => $confirmations->fields()
        );
    }

    public function saveConfirmation(Request $request)
    {
        $settings = $request->get('settings');
        if (!is_array($settings)) {
            return $this->sendError([
                'message' => __('Settings are required.', 'fluent-cart')
            ], 422);
        }

        try {
            return (new Confirmation())->save($settings);
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => $e->getMessage()
            ], 423);
        }
    }

    public function getShortcode(): array
    {
        return [
            'data' => EditorShortCodeHelper::getEmailNotificationShortcodes()
        ];
    }

    public function getPermissions()
    {
        try {
            $roles = Helper::getPermittedRoles();
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => $e->getMessage()
            ], 423);
        }

        return array('roles' => $roles);
    }

    public function savePermissions(Request $request)
    {
        try {
            return Helper::savePermissions($request->capability);
        } catch (\Exception $e) {
            $this->sendError([
                'message' => $e->getMessage()
            ], 423);
        }
    }
}
