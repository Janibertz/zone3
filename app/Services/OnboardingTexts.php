<?php

namespace App\Services;

use App\Models\AppSetting;

/**
 * Was im Onboarding über jeder Frage steht — eine Sprechblase je Schritt.
 *
 * Feste Texte statt KI: das Onboarding soll nichts kosten und in jeder
 * Sekunde gleich antworten. Gepflegt unter /admin/onboarding-texts (Jan,
 * 07.11.2026); gespeichert wird nur, was vom Standard abweicht, damit ein
 * neuer Schritt bei allen sofort seinen Text hat.
 *
 * Seit 05.12.2026 hat das Onboarding vier Schritte (Ziel, Zeit, Uhr, Coach).
 * In den ersten drei spricht Zone3 selbst (`voice = zone3`, das Zeichen statt
 * der Initialen) — der Coach ist dort noch nicht gewählt. Erst im vierten
 * stellt sich der Coach vor. Was früher unter `profile`, `model`, `strength`,
 * `bike`, `notify` und `history` gespeichert wurde, liest niemand mehr.
 *
 * Platzhalter: {name} = Vorname des Athleten, {coach} = Name des Coaches
 * (nur im Schritt „Coach“).
 *
 * Im Schritt „Coach“ stellt sich seit 05.12.2026 jeder Coach mit seinem
 * eigenen Satz vor ({@see \App\Services\Coach\CoachVoice}, Zeile `intro`).
 * Der Text hier ist dort nur noch die Vorgabe für einen Coach ohne eigenen
 * Satz — und ein im Admin geänderter Text ersetzt den eigenen Satz bei allen
 * vier ({@see isCustom()}).
 */
class OnboardingTexts
{
    public const SETTING_KEY = 'onboarding.coach_texts';

    public const MAX_LENGTH = 400;

    /** Schlüssel = Schritt im Onboarding, Reihenfolge = Admin-Seite. */
    public const DEFAULTS = [
        'goal'         => ['label' => '1 · Ziel',  'voice' => 'zone3', 'text' => 'Sag uns dein Ziel, den Rest bauen wir drumherum.'],
        'availability' => ['label' => '2 · Zeit',  'voice' => 'zone3', 'text' => 'Zone3 plant nur an diesen Tagen. Ändern geht jede Woche.'],
        'connect'      => ['label' => '3 · Uhr',   'voice' => 'zone3', 'text' => 'Mit Uhr sieht Zone3 jeden Lauf und gleicht ihn mit dem Plan ab. Ohne Uhr geht es auch.'],
        'coach'        => ['label' => '4 · Coach', 'voice' => 'coach', 'text' => 'Hi {name}, ich bin {coach}. Ich begleite dich durch jedes Training und passe deinen Plan an, wenn das Leben dazwischenkommt.'],
    ];

    /** @return array<string, string> Schritt → Text (mit Platzhaltern). */
    public static function all(): array
    {
        $saved = json_decode((string) AppSetting::get(self::SETTING_KEY, '{}'), true) ?: [];

        $texts = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = trim((string) ($saved[$key] ?? ''));
            $texts[$key] = $value !== '' ? $value : $default['text'];
        }

        return $texts;
    }

    /** Hat ein Admin den Text dieses Schritts geändert? */
    public static function isCustom(string $key): bool
    {
        $saved = json_decode((string) AppSetting::get(self::SETTING_KEY, '{}'), true) ?: [];

        return trim((string) ($saved[$key] ?? '')) !== '';
    }

    /**
     * Speichert nur Abweichungen vom Standard. Ein leeres Feld oder der
     * Standardtext selbst heißt „Standard“.
     *
     * @param array<string, ?string> $texts
     */
    public static function save(array $texts): void
    {
        $custom = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = trim((string) ($texts[$key] ?? ''));
            if ($value !== '' && $value !== $default['text']) {
                $custom[$key] = $value;
            }
        }

        AppSetting::set(self::SETTING_KEY, json_encode($custom, JSON_UNESCAPED_UNICODE));
    }

    /** @return list<array{key: string, label: string, voice: string, default: string, text: string, custom: bool}> */
    public static function forAdmin(): array
    {
        $saved = json_decode((string) AppSetting::get(self::SETTING_KEY, '{}'), true) ?: [];
        $texts = self::all();

        return array_map(fn ($key) => [
            'key'     => $key,
            'label'   => self::DEFAULTS[$key]['label'],
            'voice'   => self::DEFAULTS[$key]['voice'],
            'default' => self::DEFAULTS[$key]['text'],
            'text'    => $texts[$key],
            'custom'  => isset($saved[$key]),
        ], array_keys(self::DEFAULTS));
    }
}
