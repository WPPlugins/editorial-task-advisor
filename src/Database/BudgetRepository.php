<?php
namespace MARR\Rebuild\Database;

use MARR\Settings;

/** Append-only monthly reservations and current run totals, always read fresh. */
final class BudgetRepository extends Repository {
	public function estimated_cost_total( $month_only = false ) {
		return $this->total( (bool) $month_only, null );
	}

	public function estimated_cost_total_excluding_run( $run_id, $month_only = false ) {
		return $this->total( (bool) $month_only, (int) $run_id );
	}

	public function projected_month_cost_for_run_increase( $run_id, $current_total, $new_total ) {
		$current = $this->amount( $current_total );
		$next = $this->amount( $new_total );
		return $this->estimated_cost_total( true ) + max( 0, $next - $current );
	}

	private function total( $month_only, $excluded_run ) {
		if ( $month_only ) {
			$sql = 'SELECT COALESCE(SUM(amount_usd),0) FROM %i WHERE month_key = %s';
			$args = array( $this->services->table( 'budget_entries' ), ( new \DateTimeImmutable( 'now', Settings::site_timezone() ) )->format( 'Y-m' ) );
			if ( null !== $excluded_run ) {
				$sql .= ' AND run_id <> %d';
				$args[] = $excluded_run;
			}
		} else {
			$sql = 'SELECT COALESCE(SUM(estimated_cost_usd),0) FROM %i';
			$args = array( $this->services->table( 'runs' ) );
			if ( null !== $excluded_run ) {
				$sql .= ' WHERE id <> %d';
				$args[] = $excluded_run;
			}
		}
		return $this->amount( $this->db->get_var( $this->db->prepare( $sql, ...$args ) ) );
	}

	/**
	 * Existing v13 budget-backfill keys and site-local month attribution are
	 * retained. Unlike the reference's full-table scan, each attempt has at most
	 * 100 missing reservations; the durable migration marker stays incomplete
	 * until an independent COUNT confirms no missing reservation remains.
	 */
	public function backfill_budget_entries( array $lease ) {
		$migration = new MigrationLease( $this->services, $lease );
		if ( ! is_array( $migration->refresh() ) ) { return false; }
		$runs = $this->services->table( 'runs' );
		$entries = $this->services->table( 'budget_entries' );
		$rows = $this->db->get_results( $this->db->prepare(
			'SELECT r.id,r.estimated_cost_usd,r.created_at,r.state_version FROM %i r WHERE r.estimated_cost_usd > 0 AND NOT EXISTS (SELECT 1 FROM %i b WHERE b.run_id=r.id) ORDER BY r.id ASC LIMIT %d',
			$runs, $entries, 100
		), ARRAY_A );
		foreach ( $rows as $row ) {
			$run_id = (int) $row['id'];
			$created_at = (string) $row['created_at'];
			$month = $this->services->month_key_from_utc_mysql( $created_at );
			if ( '' === $month || $run_id < 1 ) {
				return false;
			}
			$amount = round( $this->amount( $row['estimated_cost_usd'] ), 6 );
			if ( $amount <= 0 ) {
				return false;
			}
			$current_lease = $migration->refresh();
			if ( ! is_array( $current_lease ) ) { return false; }
			// Reserve only the still-current run snapshot while this exact lease
			// owns migration. A stale worker cannot append a historical estimate
			// after takeover, settlement, or a successor's reservation.
			$written = $this->db->query( $this->db->prepare(
				'INSERT INTO %i (run_id,entry_key,amount_usd,reason,month_key,created_at)'
				. ' SELECT r.id,%s,%f,%s,%s,r.created_at FROM %i r LEFT JOIN %i existing_budget ON existing_budget.run_id=r.id'
				. ' INNER JOIN %i migration_lock ON migration_lock.option_name=%s'
				. ' WHERE r.id=%d AND BINARY r.estimated_cost_usd = BINARY %s AND BINARY r.created_at = BINARY %s AND r.state_version=%d'
				. ' AND r.estimated_cost_usd > 0 AND existing_budget.id IS NULL AND BINARY migration_lock.option_value = BINARY %s AND %d >= UNIX_TIMESTAMP()',
				$entries, hash( 'sha256', 'budget-backfill-v1|' . $run_id ), $amount, 'migration_backfill', $month,
				$runs, $entries, $this->db->options, 'marr_db_migration_lock', $run_id, (string) $row['estimated_cost_usd'], $created_at, (int) $row['state_version'], maybe_serialize( $current_lease ), (int) $current_lease['expires_at']
			) );
			if ( 1 !== (int) $written ) {
				return false;
			}
		}
		if ( ! is_array( $migration->refresh() ) ) { return false; }
		return 0 === $this->db->get_count( $this->db->prepare(
			'SELECT COUNT(*) FROM %i r WHERE r.estimated_cost_usd > 0 AND NOT EXISTS (SELECT 1 FROM %i b WHERE b.run_id=r.id)', $runs, $entries
		) );
	}

	private function amount( $value ): float {
		if ( ! ( is_int( $value ) || is_float( $value ) || is_string( $value ) ) || ! is_numeric( $value ) ) {
			throw new DatabaseException( 'cost-result' );
		}
		$value = (float) $value;
		if ( ! is_finite( $value ) || $value < 0 ) {
			throw new DatabaseException( 'cost-result' );
		}
		return $value;
	}
}
