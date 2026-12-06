<?php
/**
 * A scripted stand-in for $wpdb, so database code can be tested without a database.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Support;

/**
 * Records every statement. Answers come from rules: the first rule whose pattern matches the SQL wins.
 * A rule with $error set makes that statement fail the way wpdb does (false or null, last_error filled).
 */
class FakeWpdb {

	/**
	 * Table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';

	/**
	 * Name of the options table, like wpdb's.
	 *
	 * @var string
	 */
	public string $options = 'wp_options';

	/**
	 * Name of the users table, like wpdb's.
	 *
	 * @var string
	 */
	public string $users = 'wp_users';

	/**
	 * Database name.
	 *
	 * @var string
	 */
	public string $dbname = 'site_one';

	/**
	 * Like wpdb's setting: how many times it tries to reconnect (and then run a statement again).
	 *
	 * @var int
	 */
	public int $reconnect_retries = 5;

	/**
	 * Error text of the last statement, empty when it worked.
	 *
	 * @var string
	 */
	public string $last_error = '';

	/**
	 * Whether errors are suppressed right now, like wpdb's.
	 *
	 * @var bool
	 */
	public bool $suppressed = false;

	/**
	 * For each statement, whether errors were suppressed while it ran.
	 *
	 * @var list<bool>
	 */
	public array $suppressed_log = array();

	/**
	 * Rows of the last SELECT run with query(), as objects, like wpdb's.
	 *
	 * @var array<int, object>
	 */
	public array $last_result = array();

	/**
	 * Id of the last insert.
	 *
	 * @var int
	 */
	public int $insert_id = 0;

	/**
	 * Every statement, in order.
	 *
	 * @var list<string>
	 */
	public array $log = array();

	/**
	 * Every insert: table and row, in order.
	 *
	 * @var list<array{0: string, 1: array<string, mixed>}>
	 */
	public array $inserts = array();

	/**
	 * Every update: table, values and match, in order.
	 *
	 * @var list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
	 */
	public array $updates = array();

	/**
	 * Rules: pattern, answer and whether the statement fails.
	 *
	 * @var list<array{0: string, 1: mixed, 2: bool}>
	 */
	private array $rules = array();

	/**
	 * Adds a rule. Rules added later lose to earlier ones, so add the specific ones first.
	 *
	 * @param string $pattern Regex matched against the SQL.
	 * @param mixed  $answer  What the statement returns.
	 * @param bool   $error   Whether it fails.
	 */
	public function when( string $pattern, mixed $answer = null, bool $error = false ): self {
		$this->rules[] = array( $pattern, $answer, $error );
		return $this;
	}

	/**
	 * Answers each CONNECTION_ID() query with the next id in the list (the last one repeats).
	 *
	 * @param array<int, string> $ids Connection ids, in the order they are asked for.
	 */
	public function connection_ids( array $ids ): self {
		$asked = 0;
		return $this->when(
			'/CONNECTION_ID/',
			static function () use ( $ids, &$asked ): string {
				$id = $ids[ min( $asked, count( $ids ) - 1 ) ];
				++$asked;
				return $id;
			}
		);
	}

	/**
	 * Makes every plugin table report InnoDB.
	 *
	 * @param array<int, string> $tables Short table names.
	 */
	public function all_innodb( array $tables = array( 'match_lineups', 'audit_log' ) ): self {
		$rows = array();
		foreach ( $tables as $short ) {
			$rows[] = array(
				'name'   => $this->prefix . 'cgc_' . $short,
				'engine' => 'InnoDB',
			);
		}
		return $this->when( '/information_schema/', $rows );
	}

	/**
	 * Index of the first logged statement matching a pattern, or null.
	 *
	 * @param string $pattern Regex.
	 */
	public function position( string $pattern ): ?int {
		foreach ( $this->log as $i => $sql ) {
			if ( 1 === preg_match( $pattern, $sql ) ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * What the demo switch query answers: one row with the count and the stored value.
	 *
	 * @param string|null $value The stored value, or null for no row.
	 * @return array{found: int, option_value: string|null}
	 */
	public static function demo_switch( ?string $value ): array {
		return array(
			'found'        => null === $value ? 0 : 1,
			'option_value' => $value,
		);
	}

	/**
	 * Statements matching a pattern.
	 *
	 * @param string $pattern Regex.
	 * @return list<string>
	 */
	public function matching( string $pattern ): array {
		return array_values( array_filter( $this->log, static fn( string $sql ): bool => 1 === preg_match( $pattern, $sql ) ) );
	}

	/**
	 * Logs a statement and finds its answer.
	 *
	 * @param string $sql      SQL or a description of the call.
	 * @param mixed  $fallback Answer when no rule matches.
	 * @param mixed  $failure  Answer when the rule says it fails.
	 */
	private function run( string $sql, mixed $fallback, mixed $failure ): mixed {
		$this->log[]            = $sql;
		$this->suppressed_log[] = $this->suppressed;
		$this->last_error       = '';
		foreach ( $this->rules as $rule ) {
			if ( 1 === preg_match( $rule[0], $sql ) ) {
				if ( $rule[2] ) {
					$this->last_error = 'simulated failure';
					return $failure;
				}
				return $rule[1] instanceof \Closure ? ( $rule[1] )( $sql ) : $rule[1];
			}
		}
		if ( str_contains( $sql, 'GET_LOCK' ) ) {
			return '1'; // A named lock is given unless a test says it is busy.
		}
		if ( str_contains( $sql, 'CONNECTION_ID' ) ) {
			return '42'; // The same connection throughout, unless a test says otherwise.
		}
		return $fallback;
	}

	/**
	 * Like wpdb::prepare().
	 *
	 * @param string $query Query with %d and %s.
	 * @param mixed  ...$args Values, or one array of values.
	 */
	public function prepare( string $query, mixed ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = array_values( $args[0] );
		}
		$i = 0;
		return (string) preg_replace_callback(
			'/%[dsi]/',
			static function ( array $m ) use ( &$i, $args ): string {
				$value = $args[ $i++ ] ?? '';
				return match ( $m[0] ) {
					'%d' => (string) (int) $value,
					'%i' => '`' . str_replace( '`', '', (string) $value ) . '`',
					default => "'" . addslashes( (string) $value ) . "'",
				};
			},
			$query
		);
	}

	/**
	 * Like wpdb::esc_like().
	 *
	 * @param string $text Text.
	 */
	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * Like wpdb::suppress_errors().
	 *
	 * @param bool $suppress Whether to suppress.
	 */
	public function suppress_errors( bool $suppress = true ): bool {
		$was              = $this->suppressed;
		$this->suppressed = $suppress;
		return $was;
	}

	/**
	 * Like wpdb::flush(): forgets the last result and error.
	 */
	public function flush(): void {
		$this->last_result = array();
		$this->last_error  = '';
	}

	/**
	 * Like wpdb::query().
	 *
	 * @param string $sql SQL.
	 */
	public function query( string $sql ): int|bool {
		$answer = $this->run( $sql, 1, false );
		if ( is_array( $answer ) && ! array_is_list( $answer ) ) {
			// A row answer: kept as the last result, like wpdb does for a SELECT.
			$this->last_result = array( (object) $answer );
			return 1;
		}
		if ( null === $answer ) {
			return false; // A rule that answers nothing makes the statement fail quietly, with last_error left empty.
		}
		return $answer; // @phpstan-ignore-line
	}

	/**
	 * Like wpdb::get_var().
	 *
	 * @param string $sql SQL.
	 */
	public function get_var( string $sql ): mixed {
		return $this->run( $sql, null, null );
	}

	/**
	 * Like wpdb::get_row().
	 *
	 * @param string $sql  SQL.
	 * @param string $mode Output type.
	 */
	public function get_row( string $sql, string $mode = 'OBJECT' ): mixed {
		unset( $mode );
		return $this->run( $sql, null, null );
	}

	/**
	 * Like wpdb::get_results().
	 *
	 * @param string $sql  SQL.
	 * @param string $mode Output type.
	 */
	public function get_results( string $sql, string $mode = 'OBJECT' ): mixed {
		unset( $mode );
		return $this->run( $sql, array(), null );
	}

	/**
	 * Like wpdb::insert().
	 *
	 * @param string               $table Table.
	 * @param array<string, mixed> $data  Row.
	 */
	public function insert( string $table, array $data ): int|false {
		$this->inserts[] = array( $table, $data );
		$answer          = $this->run( 'INSERT INTO ' . $table, 1, false );
		if ( false !== $answer ) {
			++$this->insert_id;
		}
		return $answer; // @phpstan-ignore-line
	}

	/**
	 * Like wpdb::update().
	 *
	 * @param string               $table Table.
	 * @param array<string, mixed> $data  Values.
	 * @param array<string, mixed> $where Match.
	 */
	public function update( string $table, array $data, array $where ): int|false {
		$this->updates[] = array( $table, $data, $where );
		return $this->run( 'UPDATE ' . $table, 1, false ); // @phpstan-ignore-line
	}

	/**
	 * Like wpdb::delete().
	 *
	 * @param string               $table Table.
	 * @param array<string, mixed> $where Match.
	 */
	public function delete( string $table, array $where ): int|false {
		return $this->run( 'DELETE FROM ' . $table . ' WHERE ' . http_build_query( $where ), 1, false ); // @phpstan-ignore-line
	}
}
