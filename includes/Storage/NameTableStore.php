<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Storage;

use Psr\Log\LoggerInterface;
use Wikimedia\Assert\Assert;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * @since 1.31
 * @author Addshore
 */
class NameTableStore {

	/** @var array<int,string>|null */
	private $tableCache = null;

	private readonly int $cacheTTL;

	/** @var null|callable */
	private $normalizationCallback;
	/** @var null|callable */
	private $insertCallback;

	/**
	 * @param ILoadBalancer $loadBalancer A load balancer for acquiring database connections
	 * @param WANObjectCache $cache A cache manager for caching data. This can be the local
	 *        wiki's default instance even if $dbDomain refers to a different wiki, since
	 *        makeGlobalKey() is used to constructed a key that allows cached names from
	 *        the same database to be re-used between wikis. For example, enwiki and frwiki will
	 *        use the same cache keys for names from the wikidatawiki database, regardless
	 *        of the cache's default key space.
	 * @param LoggerInterface $logger
	 * @param string $table
	 * @param string $idField
	 * @param string $nameField
	 * @param callable|null $normalizationCallback Normalization to be applied to names before being
	 * saved or queried. This should be a callback that accepts and returns a single string.
	 * @param bool|string $domain Database domain ID. Use false for the local database domain.
	 * @param callable|null $insertCallback Callback to change insert fields accordingly.
	 * This parameter was introduced in 1.32
	 */
	public function __construct(
		private readonly ILoadBalancer $loadBalancer,
		private readonly WANObjectCache $cache,
		private readonly LoggerInterface $logger,
		private readonly string $table,
		private readonly string $idField,
		private readonly string $nameField,
		?callable $normalizationCallback = null,
		private readonly bool|string $domain = false,
		?callable $insertCallback = null,
	) {
		$this->normalizationCallback = $normalizationCallback;
		$this->cacheTTL = BagOStuff::TTL_MONTH;
		$this->insertCallback = $insertCallback;
	}

	/**
	 * Autocommit avoids REPEATABLE-READ snapshots that predate new names,
	 * and keeps inserts out of the caller's transaction.
	 *
	 * @param int $index A database index, like DB_PRIMARY or DB_REPLICA
	 * @return IDatabase
	 */
	private function getDBConnection( $index ) {
		return $this->loadBalancer->getConnection(
			$index, [], $this->domain, ILoadBalancer::CONN_TRX_AUTOCOMMIT
		);
	}

	/**
	 * Gets the cache key for names.
	 *
	 * The cache key is constructed based on the wiki ID passed to the constructor, and allows
	 * sharing of name tables cached for a specific database between wikis.
	 *
	 * @return string
	 */
	private function getCacheKey() {
		return $this->cache->makeGlobalKey(
			'NameTableSqlStore',
			$this->table,
			$this->loadBalancer->resolveDomainID( $this->domain )
		);
	}

	/**
	 * @param string $name
	 * @return string
	 */
	private function normalizeName( $name ) {
		if ( $this->normalizationCallback === null ) {
			return $name;
		}
		return ( $this->normalizationCallback )( $name );
	}

	/**
	 * Acquire the id of the given name.
	 * This creates a row in the table if it doesn't already exist.
	 *
	 * @param string $name
	 * @throws NameTableAccessException
	 * @return int
	 */
	public function acquireId( string $name ) {
		$name = $this->normalizeName( $name );

		$id = array_search( $name, $this->getTableFromCachesOrReplica(), true );
		return $id !== false ? $id : $this->store( $name );
	}

	/**
	 * Get the id of the given name.
	 * If the name doesn't exist this will throw.
	 * This should be used in cases where we believe the name already exists or want to check for
	 * existence.
	 *
	 * @param string $name
	 * @throws NameTableAccessException The name does not exist
	 * @return int Id
	 */
	public function getId( string $name ) {
		$name = $this->normalizeName( $name );

		$table = $this->getTableFromCachesOrReplica();
		$searchResult = array_search( $name, $table, true );
		if ( $searchResult !== false ) {
			return $searchResult;
		}

		throw NameTableAccessException::newFromDetails( $this->table, 'name', $name );
	}

	/**
	 * Get the name of the given id.
	 * If the id doesn't exist, this will throw.
	 * This should be used in cases where we believe the id already exists.
	 *
	 * Note: Calls to this method will result in a primary DB select for non existing IDs.
	 *
	 * @param int $id
	 * @throws NameTableAccessException The id does not exist
	 * @return string name
	 */
	public function getName( int $id ) {
		$table = $this->getTableFromCachesOrReplica();
		if ( !array_key_exists( $id, $table ) ) {
			// The ID can be newer than the cache or the replica
			$this->logger->info( __METHOD__ . " falling back to primary select from {$this->table} with id $id" );
			$table = $this->loadTableFromPrimary();
		}

		if ( array_key_exists( $id, $table ) ) {
			return $table[$id];
		}

		throw NameTableAccessException::newFromDetails( $this->table, 'id', $id );
	}

	/**
	 * Get the whole table, in no particular order as a map of IDs to names.
	 *
	 * This method may be subject to DB lag and process cache.
	 *
	 * @return array<int,string> Map from ID keys to string names
	 *  Example: [ 1 => 'foo', 3 => 'bar' ]
	 */
	public function getMap() {
		return $this->getTableFromCachesOrReplica();
	}

	/**
	 * @return array<int,string>
	 */
	private function getTableFromCachesOrReplica() {
		$this->tableCache ??= $this->cache->getWithSetCallback(
			$this->getCacheKey(),
			$this->cacheTTL,
			function () {
				$dbr = $this->getDBConnection( DB_REPLICA );
				return $this->loadTable( $dbr );
			}
		);

		return $this->tableCache;
	}

	/**
	 * Load the table from the primary DB into the process cache.
	 *
	 * @return array<int,string>
	 */
	private function loadTableFromPrimary() {
		$this->tableCache = $this->loadTable( $this->getDBConnection( DB_PRIMARY ) );
		return $this->tableCache;
	}

	/**
	 * Gets the table from the db
	 *
	 * @param IReadableDatabase $db
	 * @return array<int,string>
	 */
	private function loadTable( IReadableDatabase $db ) {
		$result = $db->newSelectQueryBuilder()
			->select( [
				'id' => $this->idField,
				'name' => $this->nameField
			] )
			->from( $this->table )
			->orderBy( 'id' )
			->caller( __METHOD__ )->fetchResultSet();

		$assocArray = [];
		foreach ( $result as $row ) {
			$assocArray[(int)$row->id] = $row->name;
		}

		return $assocArray;
	}

	/**
	 * Stores the given name in the DB if needed, and returns its ID.
	 *
	 * @param string $name
	 * @return int
	 */
	private function store( string $name ) {
		Assert::parameter( $name !== '', '$name', 'should not be an empty string' );
		// Note: this is only called internally so normalization of $name has already occurred.

		$dbw = $this->getDBConnection( DB_PRIMARY );

		$dbw->newInsertQueryBuilder()
			->insertInto( $this->table )
			->ignore()
			->row( $this->getFieldsToStore( $name ) )
			->caller( __METHOD__ )->execute();

		if ( $dbw->affectedRows() > 0 ) {
			$dbw->onTransactionPreCommitOrIdle(
				function () {
					$this->cache->delete( $this->getCacheKey() );
				},
				__METHOD__
			);
		}

		// Reload instead of insertId(): this also gets the ID of a concurrent insert, and drops
		// IDs of rolled-back inserts if the connection is shared (e.g. SQLite).
		$id = array_search( $name, $this->loadTableFromPrimary(), true );
		if ( $id === false ) {
			$m = "No insert possible but primary DB didn't give us a record for " .
				"'{$name}' in '{$this->table}'";
			$this->logger->error( $m );
			throw new NameTableAccessException( $m );
		}

		return $id;
	}

	/**
	 * @param string $name
	 * @param int|null $id
	 * @return array
	 */
	private function getFieldsToStore( $name, $id = null ) {
		$fields = [];

		$fields[$this->nameField] = $name;

		if ( $id !== null ) {
			$fields[$this->idField] = $id;
		}

		if ( $this->insertCallback !== null ) {
			$fields = ( $this->insertCallback )( $fields );
		}
		return $fields;
	}

}
