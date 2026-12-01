<?php

/*
 * Kraft-Katalog aus RepDB (01.12.2026, Entscheidung von Jan: alle 708
 * Übungen in den Katalog, rund 100 für Läufer aktiv, ein Bildstil).
 *
 * `map`: unsere alten Schlüssel → RepDB-ID. Der Schlüssel bleibt (er steht
 * an alten Einheiten und in der Garmin-Zuordnung), Bild und Ausführung kommen
 * von RepDB, Name, Gruppe, Equipment, Vorgaben und Muskeln bleiben unsere.
 *
 * `retire`: alte Schlüssel ohne passende RepDB-Übung. Sie werden
 * ausgeschaltet und behalten ihren Text, damit alte Einheiten lesbar bleiben.
 *
 * `active`: RepDB-Übungen, die zusätzlich zu den zugeordneten aktiv sind.
 * Danach gilt der Admin.
 *
 * Die Datei liest genau eine Migration. Danach gilt die Datenbank.
 */
return [
    'map' => [
        'squat'                   => 'bodyweight-squat',
        'goblet_squat'            => 'goblet-squat',
        'bulgarian_split_squat'   => 'bulgarian-split-squat',
        'reverse_lunge'           => 'bodyweight-reverse-lunge',
        'walking_lunge'           => 'walking-lunge',
        'lateral_lunge'           => 'side-lunge',
        'step_up'                 => 'step-ups',
        'pistol_squat'            => 'pistol-squat',
        'back_squat'              => 'squat',
        'leg_press'               => 'leg-press',
        'wall_sit'                => 'wall-sit',
        'glute_bridge'            => 'glute-bridge',
        'single_leg_glute_bridge' => 'single-leg-glute-bridge',
        'hip_thrust'              => 'dumbbell-hip-thrust',
        'romanian_deadlift'       => 'dumbbell-romanian-deadlift',
        'single_leg_deadlift'     => 'single-leg-romanian-deadlift',
        'kettlebell_swing'        => 'kettlebell-swing',
        'kettlebell_deadlift'     => 'kettlebell-deadlift',
        'deadlift'                => 'deadlift',
        'clamshell'               => 'clamshells',
        'lateral_band_walk'       => 'banded-lateral-walk',
        'nordic_curl'             => 'nordic-hamstring-curl',
        'good_morning'            => 'bodyweight-good-morning',
        'calf_raise'              => 'bodyweight-calf-raise',
        'single_leg_calf_raise'   => 'single-leg-calf-raise',
        'seated_calf_raise'       => 'seated-calf-raise',
        'plank'                   => 'plank',
        'side_plank'              => 'side-plank',
        'bird_dog'                => 'bird-dog',
        'dead_bug'                => 'dead-bug',
        'hollow_hold'             => 'hollow-body-hold',
        'pallof_press'            => 'banded-pallof-press',
        'russian_twist'           => 'russian-twist',
        'back_extension'          => 'back-extension',
        'copenhagen_plank'        => 'copenhagen-plank',
        'push_up'                 => 'push-up',
        'dumbbell_row'            => 'single-arm-db-row',
        'pull_up'                 => 'pull-up',
        'high_knees'              => 'high-knees',
        'hip_flexor_stretch'      => 'kneeling-hip-flexor-stretch',
        'pigeon_stretch'          => 'pigeon-stretch',
        'hamstring_stretch_band'  => 'banded-hamstring-stretch',
        'calf_stretch'            => 'standing-calf-stretch',
    ],

    'retire' => ['tibialis_raise', 'band_face_pull', 'single_leg_landing', 'skater_jump', 'ankle_rocks', 'hip_circles'],

    'active' => [
        // Beine
        'split-squat', 'dumbbell-split-squat', 'cossack-squat', 'isometric-split-squat', 'single-leg-box-squat',
        'step-up-to-balance', 'db-step-up-to-balance', 'kettlebell-goblet-lunge', 'banded-terminal-knee-extension',
        'reverse-nordic-curl',
        // Hüfte & Gesäß
        'single-leg-hip-thrust', 'kettlebell-hip-thrust', 'banded-glute-bridge', 'glute-bridge-hold',
        'side-lying-hip-abduction', 'fire-hydrant', 'banded-standing-hip-abduction', 'side-lying-hip-adduction',
        'kettlebell-single-leg-deadlift', 'ball-leg-curl', 'banded-sumo-walk',
        // Waden & Füße
        'kettlebell-tibialis-raise', 'dumbbell-calf-raise', 'calf-raise-hold', 'supported-single-leg-stand', 'tandem-stance',
        // Rumpf
        'bird-dog-hold', 'side-plank-leg-lift', 'bent-knee-copenhagen-raises', 'high-plank', 'bear-plank-hold',
        'suitcase-carry', 'superman', 'reverse-plank', 'lying-leg-raise', 'dumbbell-farmers-walk',
        // Oberkörper
        'band-pull-apart', 'incline-push-ups', 'knee-push-ups', 'dumbbell-shoulder-press',
        'band-shoulder-external-rotation', 'banded-standing-row', 'renegade-row',
        // Sprungkraft
        'jump-squat', 'plyo-lunge', 'box-jump',
        // Mobilität
        'worlds-greatest-stretch', '90-90-switch', 'lateral-leg-swing', 'leg-swing-front-to-back', 'bench-ankle-stretch',
        'cat-cow', 'thread-the-needle', 'standing-quad-stretch', 'bench-couch-stretch', 'butterfly-stretch',
        'inchworm', 'downward-dog-pedal', 'half-kneeling-hip-flexor-rock', 'lizard-stretch',
    ],
];
