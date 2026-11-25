<?php
namespace MediaWiki\DomainEvent;

use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;

/**
 * Service for sending domain events to registered listeners.
 *
 * @since 1.44
 *
 * @see docs/Events.md
 * @see https://www.mediawiki.org/wiki/Manual:Domain_events
 */
interface DomainEventDispatcher {

	/**
	 * Dispatch the given event to any listeners that have been registered for
	 * the given event type. The event will be dispatched to registered listeners
	 * later, after (and if) the current transaction in $dbw has been committed
	 * successfully. No listeners will be invoked within the current transaction.
	 *
	 * Implementations should aim to provide at-least-once delivery semantics,
	 * but guaranteed delivery is not a hard requirement of this interface.
	 * An application may guarantee delivery of domain events by providing
	 * an appropriate implementation (a transactional outbox).
	 *
	 * @param DomainEvent $event
	 * @param IConnectionProvider|IDatabase $dbProvider The database connection used to make the change, or a provider
	 *        of the local primary database. IDatabase is accepted since 1.48.
	 */
	public function dispatch(
		DomainEvent $event,
		IConnectionProvider|IDatabase $dbProvider
	): void;

}
