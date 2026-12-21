#
# Table structure for table 'be_users'
#
CREATE TABLE be_users (
	# Deprecated: no longer read or written, kept for rollback. Superseded by tx_oauth2_identities.
	oauth_identifier varchar(255) DEFAULT '' NOT NULL,
	oauth_identities int(11) unsigned DEFAULT '0' NOT NULL
);

#
# Table structure for table 'tx_oauth2_identities'
#
# The identifier column is binary-collated on purpose: provider subjects are case-sensitive,
# so two identities that differ only in case must never be treated as the same one.
#
CREATE TABLE tx_oauth2_identities (
	be_user int(11) unsigned DEFAULT '0' NOT NULL,
	provider varchar(64) DEFAULT '' NOT NULL,
	identifier varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT '' NOT NULL,
	last_login int(11) unsigned DEFAULT '0' NOT NULL,

	UNIQUE KEY identifier (identifier),
	KEY be_user (be_user)
);


#
# Table structure for table 'be_groups'
#
CREATE TABLE be_groups (
	gitlabGroup varchar(255) DEFAULT '' NOT NULL
);