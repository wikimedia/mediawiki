<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\DB;

/**
 * Names of the virtual database domains used by MediaWiki core.
 *
 * A virtual domain lets a group of tables be moved to another database or
 * cluster through $wgVirtualDomainsMapping. Pass one of these constants to
 * IConnectionProvider::getReplicaDatabase() or getPrimaryDatabase() when
 * querying those tables.
 *
 * @see MainConfigSchema::VirtualDomainsMapping
 * @since 1.48
 * @ingroup Database
 */
final class VirtualDomains {
	/**
	 * The link tables: pagelinks, templatelinks, imagelinks, categorylinks,
	 * externallinks, iwlinks, langlinks, existencelinks, linktarget, and
	 * collation.
	 *
	 * Queries on this domain also join page and redirect, so a database it
	 * is mapped to needs those tables too. LinkWriteDuplicator copies core's
	 * writes to them there.
	 */
	public const LINKS = 'virtual-links';

	/**
	 * The bot_passwords table. The deprecated $wgBotPasswordsCluster and
	 * $wgBotPasswordsDatabase settings map this domain too.
	 */
	public const BOTPASSWORDS = 'virtual-botpasswords';

	/** The interwiki table, if shared across a wiki farm. */
	public const INTERWIKI = 'virtual-interwiki';

	/** The interwiki table holding interlanguage prefixes, if shared across a wiki farm. */
	public const INTERWIKI_INTERLANGUAGE = 'virtual-interwiki-interlanguage';

	/** The device_bound_session table (Device Bound Session Credentials). */
	public const DBSC = 'virtual-dbsc';
}
