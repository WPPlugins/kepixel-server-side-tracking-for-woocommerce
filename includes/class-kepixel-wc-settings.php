<?php

defined('ABSPATH') || exit;

final class Kepixel_WC_Settings {
    public const OPTION = 'kepixel_wc_settings';

    public static function defaults(): array {
        return [
            'enabled' => '0',
            'gtm_container_id' => '',
            'workspace_id' => '',
            'client_id' => '',
            'site_id' => '',
            'source_id' => '',
            'runtime_binding_id' => '',
            'track_forms' => '1',
            'track_contact_clicks' => '1',
            'track_downloads' => '1',
            'track_wishlist' => '1',
            'track_promotions' => '1',
            'track_business_events' => '1',
        ];
    }

    public static function rest_schema(): array {
        $properties = [];
        foreach (array_keys(self::defaults()) as $key) {
            $properties[$key] = ['type' => 'string'];
        }
        return [
            'type' => 'object',
            'properties' => $properties,
            'additionalProperties' => false,
        ];
    }

    public static function all(): array {
        $saved = get_option(self::OPTION, []);
        return wp_parse_args(is_array($saved) ? $saved : [], self::defaults());
    }

    public static function clean_id($value): string {
        $value = strtolower(trim((string) $value));
        return preg_match('/^[a-z0-9][a-z0-9_-]{2,80}$/', $value) ? $value : '';
    }

    public static function clean_gtm($value): string {
        $value = strtoupper(trim((string) $value));
        return preg_match('/^GTM-[A-Z0-9]+$/', $value) ? $value : '';
    }

    public static function sanitize($input): array {
        $input = is_array($input) ? $input : [];
        $result = [
            'enabled' => empty($input['enabled']) ? '0' : '1',
            'gtm_container_id' => self::clean_gtm($input['gtm_container_id'] ?? ''),
            'workspace_id' => self::clean_id($input['workspace_id'] ?? ''),
            'client_id' => self::clean_id($input['client_id'] ?? ''),
            'site_id' => self::clean_id($input['site_id'] ?? ''),
            'source_id' => self::clean_id($input['source_id'] ?? ''),
            'runtime_binding_id' => self::clean_id($input['runtime_binding_id'] ?? ''),
        ];
        foreach (['track_forms','track_contact_clicks','track_downloads','track_wishlist','track_promotions','track_business_events'] as $key) {
            $result[$key] = empty($input[$key]) ? '0' : '1';
        }
        return $result;
    }

    public static function configured(): bool {
        $s = self::all();
        if ($s['enabled'] !== '1' || self::clean_gtm($s['gtm_container_id']) === '') return false;
        foreach (['workspace_id','client_id','site_id','source_id','runtime_binding_id'] as $key) {
            if (self::clean_id($s[$key] ?? '') === '') return false;
        }
        return true;
    }

    public static function identity(): array {
        $s = self::all();
        return [
            'workspace_id' => self::clean_id($s['workspace_id']),
            'client_id' => self::clean_id($s['client_id']),
            'site_id' => self::clean_id($s['site_id']),
            'source_id' => self::clean_id($s['source_id']),
            'runtime_binding_id' => self::clean_id($s['runtime_binding_id']),
        ];
    }

    public static function features(): array {
        $s = self::all();
        return [
            'forms' => $s['track_forms'] === '1',
            'contact_clicks' => $s['track_contact_clicks'] === '1',
            'downloads' => $s['track_downloads'] === '1',
            'wishlist' => $s['track_wishlist'] === '1',
            'promotions' => $s['track_promotions'] === '1',
            'business_events' => $s['track_business_events'] === '1',
        ];
    }
}
