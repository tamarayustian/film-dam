<?php
/**
 * Task 9 — Pure chronological naming tests.
 *
 * Covers Hmcc\Review\Finalizer::buildSequence():
 *  - deterministic order (captured_at, card_label, original_filename, resource_id)
 *  - contiguous 1..N sequence per event
 *  - final base/filename format YYYYMMDD_EventSlug_N.ext with lowercased extension
 *  - missing/empty/invalid captured_at rejected (never falls back to upload time)
 *  - event date/slug arguments drive the output
 */
require_once __DIR__ . '/ReviewTestSupport.php';

function test_naming()
{
    hmcc_review_test_require('include/Review/Finalizer.php');

    // Same second across cards/filenames/resources, plus one later capture.
    $items = array(
        array(
            'item_id' => 11,
            'resource_id' => 501,
            'captured_at' => '2026-12-17 09:00:00',
            'card_label' => 'Camera B',
            'original_filename' => 'IMG_0002.JPG',
            'extension' => 'JPG',
        ),
        array(
            'item_id' => 12,
            'resource_id' => 502,
            'captured_at' => '2026-12-17 09:00:00',
            'card_label' => 'Camera A',
            'original_filename' => 'IMG_0009.jpg',
            'extension' => 'jpg',
        ),
        array(
            'item_id' => 13,
            'resource_id' => 503,
            'captured_at' => '2026-12-17 09:00:00',
            'card_label' => 'Camera A',
            'original_filename' => 'IMG_0001.JPG',
            'extension' => 'JPG',
        ),
        array(
            'item_id' => 14,
            'resource_id' => 500,
            'captured_at' => '2026-12-17 09:00:00',
            'card_label' => 'Camera A',
            'original_filename' => 'IMG_0001.JPG',
            'extension' => 'JPG',
        ),
        array(
            'id' => 15,
            'resource_id' => 504,
            'captured_at' => '2026-12-17 09:00:05',
            'card_label' => 'Camera A',
            'original_filename' => 'IMG_0000.JPG',
            'extension' => 'JPG',
        ),
    );

    $result = \Hmcc\Review\Finalizer::buildSequence($items, '2026-12-17', 'SundayCelebration');
    test_assert(is_array($result) && count($result) === 5, 'buildSequence should return one entry per item');

    // Deterministic order: Camera A / IMG_0001 / resource 500 (item 14),
    // Camera A / IMG_0001 / resource 503 (item 13),
    // Camera A / IMG_0009 (item 12), Camera B (item 11), later capture (item 15).
    $expectedOrder = array(14, 13, 12, 11, 15);
    foreach ($expectedOrder as $index => $itemId) {
        $entry = $result[$itemId] ?? null;
        test_assert(is_array($entry), 'missing sequence entry for item ' . $itemId);
        if (!is_array($entry)) {
            continue;
        }
        $sequence = $index + 1;
        $expectedBase = '20261217_SundayCelebration_' . $sequence;
        test_assert(
            (int) ($entry['sequence'] ?? 0) === $sequence,
            'item ' . $itemId . ' expected sequence ' . $sequence . ', got ' . var_export($entry, true)
        );
        test_assert(
            ($entry['final_base'] ?? '') === $expectedBase,
            'item ' . $itemId . ' expected final_base ' . $expectedBase . ', got ' . var_export($entry, true)
        );
        test_assert(
            ($entry['final_filename'] ?? '') === $expectedBase . '.jpg',
            'item ' . $itemId . ' expected lowercased extension filename, got ' . var_export($entry, true)
        );
    }

    // Return keys are item ids (including `id` fallback input).
    test_assert(
        array_keys($result) === array(11, 12, 13, 14, 15) || count(array_diff(array_keys($result), array(11, 12, 13, 14, 15))) === 0,
        'result must be keyed by item_id/id'
    );

    // Slug/date args drive names; contiguous sequences with a different slug.
    $result2 = \Hmcc\Review\Finalizer::buildSequence(
        array(
            array(
                'item_id' => 21,
                'resource_id' => 601,
                'captured_at' => '2026-04-05 10:00:00',
                'card_label' => 'Card 1',
                'original_filename' => 'a.jpeg',
                'extension' => 'JPEG',
            ),
            array(
                'item_id' => 22,
                'resource_id' => 602,
                'captured_at' => '2026-04-05 10:00:01',
                'card_label' => 'Card 1',
                'original_filename' => 'b.jpg',
                'extension' => 'jpg',
            ),
        ),
        '2026-04-05',
        'BaptismCelebration'
    );
    test_assert(
        ($result2[21]['final_filename'] ?? '') === '20260405_BaptismCelebration_1.jpeg'
            && ($result2[22]['final_filename'] ?? '') === '20260405_BaptismCelebration_2.jpg',
        'different event date/slug should produce matching names, got ' . var_export($result2, true)
    );

    // Missing / empty / invalid captured_at must raise a clear error.
    $badCaptured = array('', null, 'not-a-date', '2026-13-40 10:00:00', '2026-12-17T09:00:00');
    foreach ($badCaptured as $index => $bad) {
        hmcc_review_test_expect_error(
            static function () use ($bad): void {
                \Hmcc\Review\Finalizer::buildSequence(
                    array(
                        array(
                            'item_id' => 90,
                            'resource_id' => 900,
                            'captured_at' => $bad,
                            'card_label' => 'Camera A',
                            'original_filename' => 'x.jpg',
                            'extension' => 'jpg',
                        ),
                    ),
                    '2026-12-17',
                    'SundayCelebration'
                );
            },
            'invalid captured_at case ' . $index,
            400,
            'missing_captured_at'
        );
    }

    // Invalid event date/slug rejected.
    hmcc_review_test_expect_error(
        static function (): void {
            \Hmcc\Review\Finalizer::buildSequence(array(), 'bad-date', 'SundayCelebration');
        },
        'invalid event date in buildSequence',
        400,
        'invalid_event_date'
    );
    hmcc_review_test_expect_error(
        static function (): void {
            \Hmcc\Review\Finalizer::buildSequence(array(), '2026-12-17', '');
        },
        'empty event slug in buildSequence',
        400,
        'invalid_event_slug'
    );
}
