<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * @phpstan-type SalesPolicy array{mode:string,signal_up:float,signal_down:float,approval_up:float,approval_down:float,revision:string}
 * @phpstan-type SalesAmounts array{price:float,price_ttc:float,price_min:float,price_min_ttc:float}
 * @phpstan-type SalesLevel array{before:?SalesAmounts,after:SalesAmounts}
 */
class DynamicPricesSalesPolicy
{
	public const SETTING = 'DYNAMICPRICES_SALES_POLICY';
	public const MODES = array(
		'automatic' => 'DynamicPricesModeAutomatic',
		'supervised' => 'DynamicPricesModeSupervised',
		'approval' => 'DynamicPricesModeApproval',
	);
	public const THRESHOLDS = array(
		'signal_up' => 'DynamicPricesSignalUp',
		'signal_down' => 'DynamicPricesSignalDown',
		'approval_up' => 'DynamicPricesApprovalUp',
		'approval_down' => 'DynamicPricesApprovalDown',
	);
	public const DEFAULTS = array(
		'mode' => 'automatic',
		'signal_up' => 5.0,
		'signal_down' => 5.0,
		'approval_up' => 15.0,
		'approval_down' => 15.0,
		'revision' => '',
	);

	/** @return SalesPolicy|null Null means invalid configuration. */
	public static function current(): ?array
	{
		$stored = getDolGlobalString(self::SETTING);
		if ($stored === '') {
			return self::DEFAULTS;
		}
		$decoded = json_decode($stored, true);
		return is_array($decoded) ? self::validate($decoded) : null;
	}

	/**
	 * @param array<string,mixed> $values
	 * @return SalesPolicy|null
	 */
	public static function validate(array $values): ?array
	{
		$mode = $values['mode'] ?? null;
		$revision = $values['revision'] ?? '';
		if (!is_string($mode) || !isset(self::MODES[$mode]) || !is_string($revision)
			|| ($revision !== '' && !preg_match('/^[a-f0-9]{32}$/D', $revision))) {
			return null;
		}

		$thresholds = array();
		foreach (self::THRESHOLDS as $key => $label) {
			$value = $values[$key] ?? null;
			if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) {
				return null;
			}
			$thresholds[$key] = (float) $value;
		}

		return array(
			'mode' => $mode,
			'signal_up' => $thresholds['signal_up'],
			'signal_down' => $thresholds['signal_down'],
			'approval_up' => $thresholds['approval_up'],
			'approval_down' => $thresholds['approval_down'],
			'revision' => $revision,
		);
	}

	/**
	 * Evaluate the whole set of levels together. A missing baseline or a move
	 * away from zero is significant without inventing a percentage.
	 *
	 * @param SalesPolicy $policy
	 * @param array<int,SalesLevel> $levels
	 * @return string
	 */
	public static function decision(array $policy, array $levels): string
	{
		$signal = false;
		foreach ($levels as $level) {
			foreach ($level['after'] as $field => $next) {
				$previous = $level['before'][$field] ?? null;
				if ($previous === $next) {
					continue;
				}

				$direction = $previous === null || $next > $previous ? 'up' : 'down';
				$relative = $previous === null || $previous == 0 ? INF : abs($next - $previous) / abs($previous) * 100;
				if ($policy['mode'] === 'approval' && self::reaches($relative, $policy['approval_'.$direction])) {
					return 'pending';
				}
				$signal = $signal || self::reaches($relative, $policy['signal_'.$direction]);
			}
		}

		if (!$signal) {
			return 'publish';
		}

		return $policy['mode'] === 'supervised' ? 'attention' : 'signalled';
	}

	/** @param SalesPolicy $policy */
	public static function signalsPurchase(array $policy, float $previous, float $next): bool
	{
		if ($previous === $next) {
			return false;
		}
		$threshold = $next > $previous ? $policy['signal_up'] : $policy['signal_down'];
		return $previous == 0 || self::reaches(abs($next - $previous) / abs($previous) * 100, $threshold);
	}

	private static function reaches(float $variation, float $threshold): bool
	{
		// Avoid missing exact decimal threshold equality after float division.
		return $variation >= $threshold || abs($variation - $threshold) <= max($variation, $threshold) * PHP_FLOAT_EPSILON * 8;
	}
}
