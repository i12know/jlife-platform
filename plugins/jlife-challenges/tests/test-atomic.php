<?php
/**
 * The transaction helper on a real autocommit connection: it fails closed,
 * confirms only after COMMIT, and tells a known rollback from an uncertain
 * outcome (P1A review).
 *
 * These tests use their own database connection and their own real tables,
 * outside the test framework's transaction, so a COMMIT here is a real
 * commit. A third connection checks what is stored. The tables are dropped
 * afterwards.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- test tables made and read here.

/**
 * Transaction outcome tests.
 */
class Test_Atomic extends Jlife_Challenges_TestCase {

	/**
	 * The connection the helper runs on (autocommit on, as in a web request).
	 *
	 * @var wpdb
	 */
	private $conn;

	/**
	 * A connection that only reads, to see what is committed.
	 *
	 * @var wpdb
	 */
	private $check;

	/**
	 * The framework's connection, put back after each test.
	 *
	 * @var wpdb
	 */
	private $saved;

	/**
	 * Test tables: InnoDB and MyISAM.
	 *
	 * @var string[]
	 */
	private $t = array();

	/**
	 * Make the connections and the real tables.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->saved = $wpdb;
		$this->conn  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->check = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->conn->suppress_errors( true );
		$suffix  = strtolower( wp_generate_password( 8, false ) );
		$this->t = array(
			'innodb' => 'jlife_atomic_i_' . $suffix,
			'myisam' => 'jlife_atomic_m_' . $suffix,
		);
		// Real tables: the framework would otherwise make them temporary, which other connections cannot see.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$this->check->query( "CREATE TABLE {$this->t['innodb']} (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB" );
		$this->check->query( "CREATE TABLE {$this->t['myisam']} (id INT NOT NULL PRIMARY KEY) ENGINE=MyISAM" );
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$GLOBALS['wpdb'] = $this->conn; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the helper uses the global connection.
	}

	/**
	 * Put the framework's connection back and drop the tables.
	 */
	public function tear_down() {
		$GLOBALS['wpdb'] = $this->saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
		$this->conn->query( 'ROLLBACK' );
		$this->conn->close();
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->check->query( "DROP TABLE IF EXISTS {$this->t['innodb']}, {$this->t['myisam']}" );
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->check->close();
		parent::tear_down();
	}

	/**
	 * Rows committed in a test table, seen from another connection.
	 *
	 * @param string $which innodb|myisam.
	 * @return int
	 */
	private function stored( $which = 'innodb' ) {
		return (int) $this->check->get_var( "SELECT COUNT(*) FROM {$this->t[ $which ]}" );
	}

	/**
	 * A writer that inserts one row and returns $result.
	 *
	 * @param mixed $result What the writer returns.
	 * @param bool  $ran    Set when the writer runs.
	 * @return callable
	 */
	private function writer( $result, &$ran ) {
		$table = $this->t['innodb'];
		$conn  = $this->conn;
		return static function () use ( $table, $conn, $result, &$ran ) {
			$ran = true;
			$conn->query( "INSERT INTO {$table} (id) VALUES (1)" );
			return $result;
		};
	}

	/**
	 * Replace one exact statement with one that fails, while $run runs.
	 *
	 * @param string   $statement The statement to break.
	 * @param callable $run       What to run.
	 * @return mixed
	 */
	private function breaking( $statement, callable $run ) {
		$break = static function ( $query ) use ( $statement ) {
			return trim( $query ) === $statement ? 'SELECT * FROM jlife_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		try {
			return $run();
		} finally {
			remove_filter( 'query', $break );
		}
	}

	/**
	 * Success is returned only after COMMIT, and the row is then visible to another connection.
	 */
	public function test_success_is_a_durable_commit() {
		$ran = false;
		$this->assertSame( 'ok', jlife_challenges_atomic( $this->writer( 'ok', $ran ), array( $this->t['innodb'] ) ) );
		$this->assertTrue( $ran );
		$this->assertSame( 1, $this->stored() );
		$this->assertFalse( jlife_challenges_in_transaction() );
	}

	/**
	 * A normal commit, a known rollback and the probe itself run no failing statement (MySQL has no
	 * `@@in_transaction`), so a normal write logs no database error.
	 */
	public function test_normal_writes_run_no_failing_statement() {
		global $EZSQL_ERROR;
		$before = count( (array) $EZSQL_ERROR );
		$ran    = false;
		$this->assertFalse( jlife_challenges_in_transaction() );
		$this->assertSame( 'ok', jlife_challenges_atomic( $this->writer( 'ok', $ran ), array( $this->t['innodb'] ) ) );
		$this->conn->query( "DELETE FROM {$this->t['innodb']}" );
		$out = jlife_challenges_atomic( $this->writer( new WP_Error( 'mine', 'x' ), $ran ), array( $this->t['innodb'] ) );
		$this->assertSame( 'mine', $out->get_error_code() );
		$this->assertSame( array(), array_slice( (array) $EZSQL_ERROR, $before ) );
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * The open-transaction probe itself fails before START: the state is unknown, so the outcome is not_started
	 * and the writer never runs. The SHOW fails (both backends); on MySQL, which answers SHOW with no row, the
	 * SET TRANSACTION step fails too.
	 */
	public function test_a_failing_probe_means_no_write() {
		$probes = array( "SHOW SESSION VARIABLES LIKE 'in_transaction'" );
		if ( null === $this->conn->get_row( $probes[0] ) ) {
			$probes[] = 'SET TRANSACTION READ WRITE'; // MySQL.
		}
		foreach ( $probes as $statement ) {
			$ran = false;
			$out = $this->breaking(
				$statement,
				function () use ( &$ran ) {
					$this->assertNull( jlife_challenges_in_transaction() );
					return jlife_challenges_atomic( $this->writer( 'ok', $ran ), array( $this->t['innodb'] ) );
				}
			);
			$this->assertSame( 'not_started', $out->get_error_data()['outcome'], $statement );
			$this->assertFalse( $ran, $statement );
		}
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * A WP_Error from the writer is a known rollback: it is returned as it is, and nothing is stored.
	 */
	public function test_writer_error_is_a_known_rollback() {
		$ran = false;
		$out = jlife_challenges_atomic( $this->writer( new WP_Error( 'mine', 'x' ), $ran ), array( $this->t['innodb'] ) );
		$this->assertSame( 'mine', $out->get_error_code() );
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * A non-transactional table, an unknown table or no table list: the writer never runs.
	 */
	public function test_non_transactional_tables_are_refused_before_writing() {
		foreach ( array( array( $this->t['innodb'], $this->t['myisam'] ), array( 'jlife_no_such_table' ), array() ) as $tables ) {
			$ran = false;
			$out = jlife_challenges_atomic( $this->writer( 'ok', $ran ), $tables );
			$this->assertSame( 'not_started', $out->get_error_data()['outcome'], wp_json_encode( $tables ) );
			$this->assertFalse( $ran );
		}
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * A transaction already open on the connection: the writer never runs, and the open transaction is left alone.
	 */
	public function test_an_open_transaction_is_refused() {
		$this->conn->query( 'START TRANSACTION' );
		$this->assertTrue( jlife_challenges_in_transaction() );
		$ran = false;
		$out = jlife_challenges_atomic( $this->writer( 'ok', $ran ), array( $this->t['innodb'] ) );
		$this->assertSame( 'not_started', $out->get_error_data()['outcome'] );
		$this->assertFalse( $ran );
		$this->assertTrue( jlife_challenges_in_transaction() );
		$this->conn->query( 'ROLLBACK' );
	}

	/**
	 * START TRANSACTION fails: the writer never runs.
	 */
	public function test_failed_start_writes_nothing() {
		$ran = false;
		$out = $this->breaking(
			'START TRANSACTION',
			function () use ( &$ran ) {
				return jlife_challenges_atomic( $this->writer( 'ok', $ran ), array( $this->t['innodb'] ) );
			}
		);
		$this->assertSame( 'not_started', $out->get_error_data()['outcome'] );
		$this->assertFalse( $ran );
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * COMMIT fails: the outcome is unknown, never success.
	 */
	public function test_failed_commit_is_uncertain() {
		$ran = false;
		$out = $this->breaking(
			'COMMIT',
			function () use ( &$ran ) {
				return jlife_challenges_atomic( $this->writer( 'ok', $ran ), array( $this->t['innodb'] ) );
			}
		);
		$this->assertSame( 'jlife_db', $out->get_error_code() );
		$this->assertSame( 'unknown', $out->get_error_data()['outcome'] );
		$this->assertTrue( $ran );
	}

	/**
	 * ROLLBACK fails after a writer error: the outcome is unknown, not the writer's error.
	 */
	public function test_failed_rollback_is_uncertain() {
		$ran = false;
		$out = $this->breaking(
			'ROLLBACK',
			function () use ( &$ran ) {
				return jlife_challenges_atomic( $this->writer( new WP_Error( 'mine', 'x' ), $ran ), array( $this->t['innodb'] ) );
			}
		);
		$this->assertSame( 'jlife_db', $out->get_error_code() );
		$this->assertSame( 'unknown', $out->get_error_data()['outcome'] );
		$this->conn->query( 'ROLLBACK' );
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * The server ends the transaction early (as a deadlock does): nothing is confirmed, even though COMMIT would succeed.
	 */
	public function test_a_transaction_ended_early_is_uncertain() {
		$table = $this->t['innodb'];
		$conn  = $this->conn;
		$out   = jlife_challenges_atomic(
			static function () use ( $table, $conn ) {
				$conn->query( "INSERT INTO {$table} (id) VALUES (1)" );
				$conn->query( 'ROLLBACK' ); // Stands in for the server's own rollback.
				$conn->query( "INSERT INTO {$table} (id) VALUES (2)" ); // Now stored on its own (autocommit).
				return 'ok';
			},
			array( $table )
		);
		$this->assertSame( 'unknown', $out->get_error_data()['outcome'] );
		$this->assertSame( 1, $this->stored(), 'the lone statement is stored, which is why this is not a success' );
	}

	/**
	 * A writer that throws: its writes are undone and the answer is the rollback's outcome; the exception (whose
	 * message may hold participant text) is not passed on.
	 */
	public function test_a_throwing_writer_is_undone() {
		$table = $this->t['innodb'];
		$conn  = $this->conn;
		$out   = jlife_challenges_atomic(
			static function () use ( $table, $conn ) {
				$conn->query( "INSERT INTO {$table} (id) VALUES (1)" );
				throw new RuntimeException( 'boom' );
			},
			array( $table )
		);
		$this->assertSame( 'rolled_back', $out->get_error_data()['outcome'] );
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * A writer that throws after the server ended the transaction: the rollback cannot be established, so unknown.
	 */
	public function test_a_throw_after_an_abort_is_uncertain() {
		$table = $this->t['innodb'];
		$conn  = $this->conn;
		$out   = jlife_challenges_atomic(
			static function () use ( $table, $conn ) {
				$conn->query( "INSERT INTO {$table} (id) VALUES (1)" );
				$conn->query( 'ROLLBACK' );
				throw new RuntimeException( 'boom' );
			},
			array( $table )
		);
		$this->assertSame( 'unknown', $out->get_error_data()['outcome'] );
	}

	/**
	 * The connection holding the transaction is killed mid-write. wpdb reconnects and re-runs the next statement on a
	 * new connection; that re-run must not be stored, and the outcome is unknown. Checked from another connection.
	 */
	public function test_a_lost_connection_is_not_silently_replaced() {
		$table  = $this->t['innodb'];
		$conn   = $this->conn;
		$check  = $this->check;
		$errors = $conn->suppress_errors( true );
		$out    = jlife_challenges_atomic(
			static function () use ( $table, $conn, $check ) {
				$conn->query( "INSERT INTO {$table} (id) VALUES (1)" );
				$check->query( 'KILL ' . (int) $conn->get_var( 'SELECT CONNECTION_ID()' ) );
				$conn->query( "INSERT INTO {$table} (id) VALUES (2)" ); // Re-run by wpdb on a new connection.
				$conn->query( "INSERT INTO {$table} (id) VALUES (3)" );
				return 'ok';
			},
			array( $table )
		);
		$conn->suppress_errors( $errors );
		$this->assertSame( 'unknown', $out->get_error_data()['outcome'] );
		$this->assertSame( 0, $this->stored(), 'nothing was stored on the new connection' );
		$conn->query( "INSERT INTO {$table} (id) VALUES (9)" );
		$this->assertSame( 1, $this->stored(), 'the new connection is writable again afterwards' );
	}

	/**
	 * The connection is lost at COMMIT: wpdb reconnects and re-runs COMMIT on a new connection, where it succeeds with
	 * nothing to commit. That is never a success.
	 */
	public function test_a_reconnect_at_commit_is_uncertain() {
		$table  = $this->t['innodb'];
		$conn   = $this->conn;
		$check  = $this->check;
		$kill   = static function ( $query ) use ( $conn, $check ) {
			if ( 'COMMIT' === trim( $query ) ) {
				$check->query( 'KILL ' . (int) mysqli_thread_id( $conn->dbh ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- the id without a query of its own.
			}
			return $query;
		};
		$errors = $conn->suppress_errors( true );
		add_filter( 'query', $kill );
		$out = jlife_challenges_atomic(
			static function () use ( $table, $conn ) {
				$conn->query( "INSERT INTO {$table} (id) VALUES (1)" );
				return 'ok';
			},
			array( $table )
		);
		remove_filter( 'query', $kill );
		$conn->suppress_errors( $errors );
		$this->assertWPError( $out );
		$this->assertSame( 'unknown', $out->get_error_data()['outcome'] );
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * Without an sql_mode, wpdb would skip the hook that fences a reconnect, so nothing is written.
	 */
	public function test_no_fence_means_no_write() {
		$table = $this->t['innodb'];
		$conn  = $this->conn;
		$mode  = $conn->get_var( 'SELECT @@SESSION.sql_mode' );
		$conn->query( "SET SESSION sql_mode = ''" );
		$ran = false;
		$out = jlife_challenges_atomic(
			static function () use ( &$ran ) {
				$ran = true;
				return 'ok';
			},
			array( $table )
		);
		$conn->query( $conn->prepare( 'SET SESSION sql_mode = %s', $mode ) );
		$this->assertSame( 'not_started', $out->get_error_data()['outcome'] );
		$this->assertFalse( $ran );
	}

	/**
	 * The server ends the transaction with an error, as a deadlock does, and the writer ignores that and goes on.
	 * Its later statements are stopped, so nothing is stored on its own, and the outcome is unknown because no
	 * rollback could be established.
	 */
	public function test_statements_after_an_abort_are_stopped() {
		$table = $this->t['innodb'];
		$conn  = $this->conn;
		$out   = jlife_challenges_atomic(
			static function () use ( $table, $conn ) {
				$conn->query( "INSERT INTO {$table} (id) VALUES (1)" );
				$conn->query( 'ROLLBACK' ); // The server's own rollback ...
				$conn->query( 'SELECT * FROM jlife_no_such_table' ); // ... reported as an error on the statement.
				$conn->query( "INSERT INTO {$table} (id) VALUES (2)" ); // Result ignored, as the website submit does.
				$conn->query( "INSERT INTO {$table} (id) VALUES (3)" );
				return 'ok';
			},
			array( $table )
		);
		$this->assertSame( 'unknown', $out->get_error_data()['outcome'] );
		$this->assertSame( 0, $this->stored(), 'nothing after the abort was stored' );
	}

	/**
	 * A failed read inside the transaction (a read-back error) fails the write even if the writer reports success;
	 * with the transaction still open, the rollback is established.
	 */
	public function test_a_failed_read_rolls_back() {
		$table = $this->t['innodb'];
		$conn  = $this->conn;
		$out   = jlife_challenges_atomic(
			static function () use ( $table, $conn ) {
				$conn->query( "INSERT INTO {$table} (id) VALUES (1)" );
				$conn->get_var( 'SELECT body FROM jlife_no_such_table' );
				return 'ok';
			},
			array( $table )
		);
		$this->assertSame( 'rolled_back', $out->get_error_data()['outcome'] );
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * A writer error after the server ended the transaction is not reported as a rollback.
	 */
	public function test_a_writer_error_after_an_abort_is_uncertain() {
		$table = $this->t['innodb'];
		$conn  = $this->conn;
		$out   = jlife_challenges_atomic(
			static function () use ( $table, $conn ) {
				$conn->query( "INSERT INTO {$table} (id) VALUES (1)" );
				$conn->query( 'ROLLBACK' );
				return new WP_Error( 'not_saved', 'x' );
			},
			array( $table )
		);
		$this->assertSame( 'jlife_db', $out->get_error_code() );
		$this->assertSame( 'unknown', $out->get_error_data()['outcome'] );
	}
}
