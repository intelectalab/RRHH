<?php

namespace App\Shared\Branding;

use App\Shared\Features\PlanFeatures;
use App\Shared\Files\FileService;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * WLB-1 · WLB-3 · WLB-4 · Marca aplicada de la organización (o de una empresa con marca propia, RN-WLB-05): la que la
 * interfaz, el portal y los correos usan sin desplegar nada. Solo cuenta lo publicado y lo que el plan permite: logo y
 * nombre siempre (RN-WLB-01); colores, remitente propio y ocultar la marca del producto según las funcionalidades del
 * plan. Lo que el plan ya no trae se conserva guardado y deja de aplicarse.
 */
final class BrandingResolver
{
    public const FEATURE_COLORS = 'white_label.colors';

    public const FEATURE_DOMAIN = 'white_label.domain';

    public const FEATURE_EMAIL = 'white_label.email';

    public const FEATURE_REMOVE_BRAND = 'white_label.remove_product_brand';

    public const FEATURES = [self::FEATURE_COLORS, self::FEATURE_DOMAIN, self::FEATURE_EMAIL, self::FEATURE_REMOVE_BRAND];

    public function __construct(private readonly PlanFeatures $features, private readonly FileService $files) {}

    /** @return array<string, bool> funcionalidad → habilitada por el plan */
    public function features(): array
    {
        $out = [];
        foreach (self::FEATURES as $code) {
            $out[$code] = $this->features->enabled($code);
        }

        return $out;
    }

    /**
     * Fila guardada de la organización (legal_entity_id nulo) o de una empresa.
     */
    public function row(?string $legalEntityId): ?\stdClass
    {
        $q = DB::table('tenant_brandings');
        $legalEntityId === null ? $q->whereNull('legal_entity_id') : $q->where('legal_entity_id', $legalEntityId);

        /** @var \stdClass|null */
        return $q->first();
    }

    /**
     * Marca aplicada: la de la empresa si tiene una publicada; si no, la de la organización; si tampoco, ninguna.
     *
     * @return array{branded: bool, source: string, product_name: string|null, primary_color: string|null, accent_color: string|null, login_message: string|null, email_footer: string|null, email_sender_name: string|null, hide_product_brand: bool, logo_file_id: string|null, logo_dark_file_id: string|null, favicon_file_id: string|null, theme_tokens: array<string, mixed>|null}
     */
    public function effective(?string $legalEntityId = null): array
    {
        $row = null;
        $source = 'none';
        if ($legalEntityId !== null) {
            $own = $this->row($legalEntityId);
            if ($own !== null && $own->published_at !== null) {
                [$row, $source] = [$own, 'legal_entity'];
            }
        }
        if ($row === null) {
            $org = $this->row(null);
            if ($org !== null && $org->published_at !== null) {
                [$row, $source] = [$org, 'organization'];
            }
        }
        $features = $this->features();
        $colors = $row !== null && $features[self::FEATURE_COLORS];
        $tokens = $colors && $row->theme_tokens !== null ? json_decode((string) $row->theme_tokens, true) : null;

        return [
            'branded' => $row !== null,
            'source' => $source,
            'product_name' => $row?->product_name,
            'primary_color' => $colors ? $row->primary_color : null,
            'accent_color' => $colors ? $row->accent_color : null,
            'login_message' => $row?->login_message,
            'email_footer' => $row?->email_footer,
            'email_sender_name' => $row?->email_sender_name,
            'hide_product_brand' => $row !== null && (bool) $row->hide_product_brand && $features[self::FEATURE_REMOVE_BRAND],
            'logo_file_id' => $row?->logo_file_id === null ? null : (string) $row->logo_file_id,
            'logo_dark_file_id' => $row?->logo_dark_file_id === null ? null : (string) $row->logo_dark_file_id,
            'favicon_file_id' => $row?->favicon_file_id === null ? null : (string) $row->favicon_file_id,
            'theme_tokens' => is_array($tokens) ? $tokens : null,
        ];
    }

    /**
     * WLB-3 · Cuerpo HTML del correo con la marca aplicada (logo, nombre, color y pie). Null si la organización no
     * publicó una marca: el correo sale con la plantilla de la plataforma, como hasta ahora.
     */
    public function emailHtml(string $subject, string $body, ?string $legalEntityId = null): ?string
    {
        if (TenancyScope::current() === null) {
            return null;
        }
        $b = $this->effective($legalEntityId);
        if (! $b['branded']) {
            return null;
        }
        $color = $b['primary_color'] ?? '#1F2937';
        $name = e((string) ($b['product_name'] ?? ''));
        $logo = '';
        if ($b['logo_file_id'] !== null) {
            try {
                $file = $this->files->publicContents($b['logo_file_id']);
                if ($file !== null) {
                    $logo = '<img src="data:'.e($file['mime']).';base64,'.base64_encode($file['contents']).'" alt="'.$name.'" style="max-height:48px">';
                }
            } catch (Throwable) {
                $logo = '';
            }
        }
        $header = $logo !== '' ? $logo : '<strong style="font-size:18px;color:#ffffff">'.$name.'</strong>';
        $footer = $b['email_footer'] !== null ? '<p style="color:#6B7280;font-size:12px">'.nl2br(e((string) $b['email_footer'])).'</p>' : '';

        return '<!doctype html><html><head><meta charset="utf-8"><title>'.e($subject).'</title></head>'
            .'<body style="margin:0;background:#F3F4F6;font-family:Arial,sans-serif">'
            .'<div style="max-width:600px;margin:0 auto;background:#ffffff">'
            .'<div style="background:'.e($color).';padding:16px 24px">'.$header.'</div>'
            .'<div style="padding:24px;color:#111827;font-size:14px;line-height:1.5">'.nl2br(e($body)).'</div>'
            .'<div style="padding:0 24px 24px">'.$footer.'</div></div></body></html>';
    }
}
