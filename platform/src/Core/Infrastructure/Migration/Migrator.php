<?php
namespace Delnavazan\Platform\Core\Infrastructure\Migration;
final class Migrator {
	/**
	 * Phase 2A.2-R1 commercial purchase, funding and current-Term capacity storage.
	 *
	 * Additive only: it creates the commercial authority storage, performs no backfill, infers no
	 * purchase, settles no obligation, creates no Term/Lesson/schedule row and adds no provider
	 * column, notification table or cross-Term recurring-enrolment authority. Money is stored as an
	 * exact integer number of minor units with an explicit currency; no floating point is used.
	 */
	private static function install_commercial_purchase_authority():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}commercial_account_roots (id bigint unsigned NOT NULL AUTO_INCREMENT,student_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY student_id(student_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_policies (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,policy_key varchar(64) NOT NULL,policy_version int unsigned NOT NULL,policy_value varchar(191) NULL,value_type varchar(24) NULL,effective_from datetime NULL,status varchar(16) NOT NULL,reason_code varchar(64) NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY policy_version(policy_key,policy_version),KEY policy_status(policy_key,status)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_products (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,course_id bigint unsigned NOT NULL,name_fa varchar(191) NULL,name_en varchar(191) NULL,status varchar(32) NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY course_id(course_id),KEY status(status),KEY archived_at(archived_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_prices (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,product_id bigint unsigned NOT NULL,region_code varchar(8) NOT NULL,currency char(3) NOT NULL,amount_minor bigint unsigned NOT NULL,status varchar(32) NOT NULL,active_slot tinyint unsigned NULL,effective_from datetime NULL,effective_until datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY product_region(product_id,region_code,active_slot),KEY currency(currency),KEY status(status)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_promotions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,code_digest char(64) NULL,name varchar(191) NULL,kind varchar(16) NOT NULL,percentage_bp int unsigned NULL,fixed_amount_minor bigint unsigned NULL,currency char(3) NULL,product_id bigint unsigned NULL,first_term_only tinyint unsigned NOT NULL DEFAULT 0,max_redemptions int unsigned NULL,per_beneficiary_limit tinyint unsigned NOT NULL DEFAULT 1,stackable tinyint unsigned NOT NULL DEFAULT 0,valid_from datetime NULL,valid_until datetime NULL,status varchar(32) NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY code_digest(code_digest),KEY status(status),KEY product_id(product_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_promotion_redemptions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,promotion_id bigint unsigned NOT NULL,beneficiary_student_id bigint unsigned NOT NULL,offer_id bigint unsigned NOT NULL,redemption_sequence int unsigned NOT NULL,state varchar(16) NOT NULL,consumed_at datetime NOT NULL,revoked_at datetime NULL,revoked_by bigint unsigned NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY offer_id(offer_id),UNIQUE KEY promotion_sequence(promotion_id,beneficiary_student_id,redemption_sequence),KEY promotion_id(promotion_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_account_adjustments (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,beneficiary_student_id bigint unsigned NOT NULL,kind varchar(16) NOT NULL,percentage_bp int unsigned NULL,amount_minor bigint unsigned NULL,currency char(3) NULL,product_id bigint unsigned NULL,state varchar(16) NOT NULL,consumed_offer_id bigint unsigned NULL,consumed_at datetime NULL,revoked_at datetime NULL,revoked_by bigint unsigned NULL,reason_code varchar(64) NOT NULL,granted_at datetime NOT NULL,granted_by bigint unsigned NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,adjustment_version int unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY student_state(beneficiary_student_id,state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_account_adjustment_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,adjustment_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(16) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,offer_id bigint unsigned NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY adjustment_sequence(adjustment_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_offers (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,beneficiary_student_id bigint unsigned NOT NULL,authority_basis varchar(32) NOT NULL,principal_link_id bigint unsigned NULL,guardian_grant_id bigint unsigned NULL,source_kind varchar(32) NOT NULL,continuation_case_id bigint unsigned NOT NULL,intro_lesson_id bigint unsigned NOT NULL,slot_authority_id bigint unsigned NULL,reservation_id bigint unsigned NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,product_id bigint unsigned NOT NULL,course_price_id bigint unsigned NOT NULL,region_code varchar(8) NOT NULL,currency char(3) NOT NULL,base_amount_minor bigint unsigned NOT NULL,discount_total_minor bigint unsigned NOT NULL,amount_due_minor bigint unsigned NOT NULL,plan_kind varchar(24) NOT NULL,committed_sessions smallint unsigned NOT NULL,promotion_id bigint unsigned NULL,promotion_amount_minor bigint unsigned NULL,account_adjustment_id bigint unsigned NULL,account_adjustment_amount_minor bigint unsigned NULL,calculation_version varchar(32) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,issued_at datetime NOT NULL,expires_at datetime NULL,state varchar(16) NOT NULL,offer_version int unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY student_state(beneficiary_student_id,state),KEY continuation(continuation_case_id,state),KEY reservation_id(reservation_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_offer_adjustments (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,offer_id bigint unsigned NOT NULL,application_order tinyint unsigned NOT NULL,source_type varchar(24) NOT NULL,source_id bigint unsigned NULL,kind varchar(16) NOT NULL,percentage_bp int unsigned NULL,amount_minor bigint unsigned NULL,applied_amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,snapshot_digest char(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY offer_application(offer_id,application_order)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_offer_policies (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,offer_id bigint unsigned NOT NULL,policy_key varchar(64) NOT NULL,policy_version int unsigned NOT NULL,effective_from datetime NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY offer_policy(offer_id,policy_key)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_offer_obligations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,offer_id bigint unsigned NOT NULL,obligation_sequence tinyint unsigned NOT NULL,sessions_from smallint unsigned NOT NULL,sessions_to smallint unsigned NOT NULL,sessions_covered smallint unsigned NOT NULL,amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,due_at datetime NULL,obligation_reference_digest char(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY offer_sequence(offer_id,obligation_sequence),UNIQUE KEY obligation_reference_digest(obligation_reference_digest)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_purchases (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,offer_id bigint unsigned NOT NULL,beneficiary_student_id bigint unsigned NOT NULL,product_id bigint unsigned NOT NULL,currency char(3) NOT NULL,amount_minor bigint unsigned NOT NULL,plan_kind varchar(24) NOT NULL,state varchar(16) NOT NULL,reconciliation_state varchar(24) NOT NULL,accepted_at datetime NOT NULL,first_evidence_id bigint unsigned NOT NULL,purchase_version int unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY offer_id(offer_id),KEY beneficiary(beneficiary_student_id),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_entitlements (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,purchase_id bigint unsigned NOT NULL,beneficiary_student_id bigint unsigned NOT NULL,session_count smallint unsigned NOT NULL,state varchar(16) NOT NULL,term_id bigint unsigned NULL,enrolment_id bigint unsigned NULL,issued_at datetime NOT NULL,bound_at datetime NULL,entitlement_version int unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY purchase_id(purchase_id),UNIQUE KEY term_id(term_id),KEY beneficiary(beneficiary_student_id),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_term_funding_plans (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,term_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NOT NULL,entitlement_id bigint unsigned NOT NULL,purchase_id bigint unsigned NOT NULL,offer_id bigint unsigned NOT NULL,committed_sessions smallint unsigned NOT NULL,plan_kind varchar(24) NOT NULL,bound_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY term_id(term_id),UNIQUE KEY entitlement_id(entitlement_id),KEY enrolment_id(enrolment_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_payment_evidence (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,provider_key varchar(32) NOT NULL,provider_account_digest char(64) NULL,evidence_reference_digest char(64) NOT NULL,evidence_fact_digest char(64) NOT NULL,evidence_kind varchar(16) NOT NULL,amount_minor bigint unsigned NULL,currency char(3) NULL,obligation_reference_digest char(64) NULL,provider_occurred_at datetime NULL,ingested_at datetime NOT NULL,processing_state varchar(16) NOT NULL,reason_code varchar(64) NULL,offer_id bigint unsigned NULL,purchase_id bigint unsigned NULL,obligation_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY provider_reference(provider_key,evidence_reference_digest),KEY processing_state(processing_state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_payment_facts (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,purchase_id bigint unsigned NOT NULL,evidence_id bigint unsigned NOT NULL,obligation_id bigint unsigned NOT NULL,amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY evidence_id(evidence_id),KEY purchase_id(purchase_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_obligation_settlements (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,obligation_id bigint unsigned NOT NULL,evidence_id bigint unsigned NOT NULL,amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,settled_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY obligation_id(obligation_id),UNIQUE KEY evidence_id(evidence_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_recurring_patterns (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,source_kind varchar(32) NOT NULL,source_slot_authority_id bigint unsigned NOT NULL,intro_lesson_id bigint unsigned NOT NULL,weekday tinyint unsigned NOT NULL,local_wall_time time NOT NULL,schedule_timezone varchar(64) NOT NULL,duration_minutes smallint unsigned NOT NULL,buffer_minutes smallint unsigned NOT NULL,anchor_starts_at_utc datetime NOT NULL,anchor_local_wall_date date NOT NULL,pattern_version int unsigned NOT NULL,rule_version varchar(48) NOT NULL,state varchar(16) NOT NULL,superseded_by_pattern_id bigint unsigned NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY source_slot_authority_id(source_slot_authority_id),KEY teacher_state(teacher_id,state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_capacity_claims (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,entitlement_id bigint unsigned NULL,purchase_id bigint unsigned NULL,term_id bigint unsigned NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,source_kind varchar(32) NOT NULL,pattern_id bigint unsigned NULL,predecessor_reservation_id bigint unsigned NULL,committed_sessions smallint unsigned NOT NULL,interval_count smallint unsigned NOT NULL,state varchar(16) NOT NULL,release_reason_code varchar(64) NULL,established_at datetime NOT NULL,released_at datetime NULL,claim_version int unsigned NOT NULL,rule_version varchar(48) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY teacher_state(teacher_id,state),KEY entitlement_id(entitlement_id),KEY term_id(term_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_capacity_claim_intervals (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,claim_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,interval_sequence tinyint unsigned NOT NULL,expected_session smallint unsigned NOT NULL,starts_at_utc datetime NOT NULL,ends_at_utc datetime NOT NULL,occupied_ends_at_utc datetime NOT NULL,duration_minutes smallint unsigned NOT NULL,buffer_minutes smallint unsigned NOT NULL,schedule_timezone varchar(64) NOT NULL,local_wall_date date NOT NULL,local_wall_time time NOT NULL,state varchar(16) NOT NULL,satisfied_lesson_id bigint unsigned NULL,satisfied_schedule_version_id bigint unsigned NULL,satisfied_at datetime NULL,released_at datetime NULL,interval_version int unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY claim_sequence(claim_id,interval_sequence),KEY teacher_capacity(teacher_id,state,starts_at_utc,occupied_ends_at_utc),KEY claim_state(claim_id,state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_exceptions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,reason_code varchar(64) NOT NULL,severity varchar(16) NOT NULL,state varchar(16) NOT NULL,fingerprint char(64) NOT NULL,summary varchar(255) NOT NULL,safe_detail text NULL,student_id bigint unsigned NULL,teacher_id bigint unsigned NULL,offer_id bigint unsigned NULL,purchase_id bigint unsigned NULL,obligation_id bigint unsigned NULL,evidence_id bigint unsigned NULL,claim_id bigint unsigned NULL,term_id bigint unsigned NULL,detected_at datetime NOT NULL,last_seen_at datetime NOT NULL,occurrence_count int unsigned NOT NULL,resolved_at datetime NULL,resolved_by bigint unsigned NULL,resolution_note text NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY fingerprint_state(fingerprint,state),KEY reason_state(reason_code,state),KEY detected_at(detected_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}commercial_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,student_id bigint unsigned NULL,teacher_id bigint unsigned NULL,offer_id bigint unsigned NULL,obligation_id bigint unsigned NULL,purchase_id bigint unsigned NULL,entitlement_id bigint unsigned NULL,claim_id bigint unsigned NULL,term_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY offer_id(offer_id),KEY purchase_id(purchase_id),KEY term_id(term_id)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed: ' . $wpdb->last_error); }
	}

	/**
	 * Fail closed unless the Phase-R1 commercial storage is exactly as designed.
	 *
	 * The verifier rejects provider-specific or payment-provider columns on canonical commercial
	 * storage, rejects a mutable column on an append-only evidence/event/command table, rejects a
	 * non-InnoDB table, rejects a malformed digest column and rejects any Term/Lesson/schedule or
	 * notification storage smuggled into this phase.
	 */
	private static function verify_commercial_purchase_schema():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$spec = array(
			'commercial_account_roots' => array('student_id','created_at','created_by'),
			'commercial_policies' => array('uid','policy_key','policy_version','policy_value','value_type','effective_from','status','reason_code','evidence_channel','evidence_reference_digest','evidence_at','recorded_at','recorded_by'),
			'commercial_products' => array('uid','reference_code','course_id','status','created_at','updated_at','archived_at'),
			'commercial_prices' => array('uid','reference_code','product_id','region_code','currency','amount_minor','status','active_slot','effective_from','effective_until'),
			'commercial_promotions' => array('uid','reference_code','code_digest','kind','percentage_bp','fixed_amount_minor','currency','product_id','first_term_only','max_redemptions','per_beneficiary_limit','stackable','valid_from','valid_until','status'),
			'commercial_promotion_redemptions' => array('uid','promotion_id','beneficiary_student_id','offer_id','redemption_sequence','state','consumed_at','revoked_at'),
			'commercial_account_adjustments' => array('uid','reference_code','beneficiary_student_id','kind','percentage_bp','amount_minor','currency','product_id','state','consumed_offer_id','consumed_at','revoked_at','revoked_by','reason_code','granted_at','granted_by','evidence_channel','evidence_reference_digest','evidence_at','adjustment_version'),
			'commercial_account_adjustment_events' => array('uid','adjustment_id','event_sequence','event_type','from_state','to_state','offer_id','reason_code','evidence_channel','evidence_reference_digest','occurred_at','recorded_at','recorded_by'),
			'commercial_offers' => array('uid','reference_code','beneficiary_student_id','authority_basis','principal_link_id','guardian_grant_id','source_kind','continuation_case_id','intro_lesson_id','slot_authority_id','reservation_id','student_id','teacher_id','course_id','product_id','course_price_id','region_code','currency','base_amount_minor','discount_total_minor','amount_due_minor','plan_kind','committed_sessions','promotion_id','promotion_amount_minor','account_adjustment_id','account_adjustment_amount_minor','calculation_version','evidence_channel','evidence_reference_digest','evidence_at','issued_at','expires_at','state','offer_version'),
			'commercial_offer_adjustments' => array('uid','offer_id','application_order','source_type','source_id','kind','percentage_bp','amount_minor','applied_amount_minor','currency','snapshot_digest'),
			'commercial_offer_policies' => array('uid','offer_id','policy_key','policy_version','effective_from'),
			'commercial_offer_obligations' => array('uid','offer_id','obligation_sequence','sessions_from','sessions_to','sessions_covered','amount_minor','currency','due_at','obligation_reference_digest'),
			'commercial_purchases' => array('uid','reference_code','offer_id','beneficiary_student_id','product_id','currency','amount_minor','plan_kind','state','reconciliation_state','accepted_at','first_evidence_id','purchase_version'),
			'commercial_entitlements' => array('uid','reference_code','purchase_id','beneficiary_student_id','session_count','state','term_id','enrolment_id','issued_at','bound_at','entitlement_version'),
			'commercial_term_funding_plans' => array('uid','term_id','enrolment_id','entitlement_id','purchase_id','offer_id','committed_sessions','plan_kind','bound_at'),
			'commercial_payment_evidence' => array('uid','reference_code','provider_key','provider_account_digest','evidence_reference_digest','evidence_fact_digest','evidence_kind','amount_minor','currency','obligation_reference_digest','provider_occurred_at','ingested_at','processing_state','reason_code','offer_id','purchase_id','obligation_id'),
			'commercial_payment_facts' => array('uid','purchase_id','evidence_id','obligation_id','amount_minor','currency','occurred_at','recorded_at'),
			'commercial_obligation_settlements' => array('uid','obligation_id','evidence_id','amount_minor','currency','settled_at'),
			'commercial_recurring_patterns' => array('uid','reference_code','student_id','teacher_id','course_id','source_kind','source_slot_authority_id','intro_lesson_id','weekday','local_wall_time','schedule_timezone','duration_minutes','buffer_minutes','anchor_starts_at_utc','anchor_local_wall_date','pattern_version','rule_version','state','superseded_by_pattern_id','evidence_channel','evidence_reference_digest','evidence_at','recorded_at','recorded_by'),
			'commercial_capacity_claims' => array('uid','reference_code','entitlement_id','purchase_id','term_id','student_id','teacher_id','course_id','source_kind','pattern_id','predecessor_reservation_id','committed_sessions','interval_count','state','release_reason_code','established_at','released_at','claim_version','rule_version','evidence_channel','evidence_reference_digest','evidence_at'),
			'commercial_capacity_claim_intervals' => array('uid','claim_id','teacher_id','interval_sequence','expected_session','starts_at_utc','ends_at_utc','occupied_ends_at_utc','duration_minutes','buffer_minutes','schedule_timezone','local_wall_date','local_wall_time','state','satisfied_lesson_id','satisfied_schedule_version_id','satisfied_at','released_at','interval_version'),
			'commercial_exceptions' => array('uid','reference_code','reason_code','severity','state','fingerprint','summary','safe_detail','student_id','teacher_id','offer_id','purchase_id','obligation_id','evidence_id','claim_id','term_id','detected_at','last_seen_at','occurrence_count','resolved_at','resolved_by','resolution_note'),
			'commercial_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','student_id','teacher_id','offer_id','obligation_id','purchase_id','entitlement_id','claim_id','term_id','result_state','result_id'),
		);
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) );
			if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: commercial storage must use InnoDB: '.$table);
			foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			foreach ( array( 'stripe','google','paypal','braintree','provider_subscription','provider_intent' ) as $forbidden ) if ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '%{$forbidden}%'" ) ) throw new \RuntimeException('Migration verification failed: commercial storage must stay provider-neutral: '.$table);
		}
		// Append-only commercial evidence, history and command storage may never carry a mutable column.
		foreach ( array('commercial_policies','commercial_account_adjustment_events','commercial_offer_adjustments','commercial_offer_policies','commercial_offer_obligations','commercial_payment_evidence','commercial_payment_facts','commercial_obligation_settlements','commercial_term_funding_plans','commercial_commands') as $table ) {
			if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE 'updated_at'") ) throw new \RuntimeException('Migration verification failed: commercial evidence must be append-only: '.$table);
		}
		foreach ( array(
			array('commercial_commands','command_key_digest'),array('commercial_commands','command_payload_digest'),
			array('commercial_offer_obligations','obligation_reference_digest'),array('commercial_offer_adjustments','snapshot_digest'),
			array('commercial_payment_evidence','evidence_reference_digest'),array('commercial_exceptions','fingerprint'),
			array('commercial_payment_evidence','evidence_fact_digest'),
		) as $shape ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");
			if ( ! $row || strtolower( $row->Type ) !== 'char(64)' || $row->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: commercial digest structure '.$shape[0].'.'.$shape[1]);
		}
		foreach ( array(
			array('commercial_account_roots','student_id',true),array('commercial_prices','product_region',true),array('commercial_promotions','code_digest',true),
			array('commercial_promotion_redemptions','offer_id',true),array('commercial_promotion_redemptions','promotion_sequence',true),
			array('commercial_offer_adjustments','offer_application',true),array('commercial_offer_policies','offer_policy',true),
			array('commercial_offer_obligations','offer_sequence',true),array('commercial_offer_obligations','obligation_reference_digest',true),
			array('commercial_purchases','offer_id',true),array('commercial_entitlements','purchase_id',true),array('commercial_entitlements','term_id',true),
			array('commercial_term_funding_plans','term_id',true),array('commercial_term_funding_plans','entitlement_id',true),
			array('commercial_payment_evidence','provider_reference',true),array('commercial_payment_facts','evidence_id',true),
			array('commercial_obligation_settlements','obligation_id',true),array('commercial_obligation_settlements','evidence_id',true),
			array('commercial_recurring_patterns','source_slot_authority_id',true),array('commercial_capacity_claim_intervals','claim_sequence',true),
			array('commercial_capacity_claim_intervals','teacher_capacity',false),array('commercial_capacity_claims','teacher_state',false),
			array('commercial_exceptions','fingerprint_state',false),array('commercial_commands','command_key_digest',true),
		) as $index ) if ( ! self::has_index( $p.$index[0], $index[1], $index[2] ) ) throw new \RuntimeException('Migration verification failed: commercial index '.$index[1]);
		foreach ( array(
			array('commercial_offers','state'),array('commercial_offers','amount_due_minor'),array('commercial_offers','currency'),
			array('commercial_capacity_claim_intervals','state'),array('commercial_capacity_claim_intervals','starts_at_utc'),
			array('commercial_payment_evidence','processing_state'),array('commercial_entitlements','state'),
			array('commercial_purchases','reconciliation_state'),array('commercial_policies','policy_key'),
		) as $required ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$required[0]} LIKE '{$required[1]}'");
			if ( ! $row || $row->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: commercial column '.$required[0].'.'.$required[1]);
		}
		// This phase owns no academic or delivery storage of its own.
		foreach ( array('commercial_terms','commercial_lessons','commercial_schedules','commercial_notifications','commercial_notification_intents','commercial_subscriptions','commercial_renewals') as $forbidden ) {
			$physical = $p . $forbidden;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) === $physical ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-R1 must not own academic or notification storage: '.$forbidden);
		}
	}
	/** Schema 031 is additive, repeat-safe and owns access artefacts only. */
	private static function install_portal_facing_services_principal_authorization():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
		"CREATE TABLE {$p}portal_lesson_capability_roots (id bigint unsigned NOT NULL AUTO_INCREMENT,lesson_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY lesson(lesson_id)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}portal_public_capabilities (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,schedule_version_id bigint unsigned NOT NULL,subject_student_id bigint unsigned NULL,purpose varchar(24) NOT NULL,generation int unsigned NOT NULL,handle_digest char(64) NOT NULL,token_digest char(64) NOT NULL,join_target_ciphertext blob NULL,join_target_nonce varchar(64) NULL,join_target_key_version varchar(16) NULL,join_target_cipher_version varchar(16) NULL,join_target_host varchar(255) NULL,state varchar(16) NOT NULL,active_slot tinyint unsigned NULL,issued_at datetime NOT NULL,expires_at datetime NOT NULL,consumed_at datetime NULL,consumed_action_event_id bigint unsigned NULL,revoked_at datetime NULL,revoked_by bigint unsigned NULL,revocation_reason_code varchar(64) NULL,superseded_by_capability_id bigint unsigned NULL,reason_code varchar(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY handle_digest(handle_digest),UNIQUE KEY token_digest(token_digest),UNIQUE KEY lesson_purpose_generation(lesson_id,purpose,generation),UNIQUE KEY lesson_purpose_active(lesson_id,purpose,active_slot),KEY lesson_purpose_state(lesson_id,purpose,state),KEY subject_student(subject_student_id),KEY expiry(expires_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}portal_public_capability_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,capability_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(16) NOT NULL,purpose varchar(24) NOT NULL,generation int unsigned NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,recorded_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY lesson_sequence(lesson_id,event_sequence),KEY capability_event(capability_id,event_type)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}portal_public_capability_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(32) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,lesson_id bigint unsigned NOT NULL,purpose varchar(24) NOT NULL,expected_capability_id bigint unsigned NULL,expected_generation int unsigned NULL,expected_state varchar(16) NULL,join_target_host varchar(255) NULL,reason_code varchar(64) NULL,result_capability_id bigint unsigned NULL,result_state varchar(24) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY lesson_operation(lesson_id,operation),KEY result_capability(result_capability_id)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}portal_public_action_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,capability_id bigint unsigned NULL,lesson_id bigint unsigned NULL,purpose varchar(24) NOT NULL,action_sequence int unsigned NOT NULL,action_state varchar(24) NOT NULL,resolved_student_id bigint unsigned NULL,confirmation_digest char(64) NULL,redemption_key_digest char(64) NOT NULL,handoff_target varchar(32) NULL,handoff_reference_id bigint unsigned NULL,outcome_reason_code varchar(64) NULL,request_fingerprint_digest char(64) NOT NULL,occurred_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY redemption_key_digest(redemption_key_digest),UNIQUE KEY capability_sequence(capability_id,action_sequence),KEY lesson_action(lesson_id,action_state),KEY capability_action(capability_id)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}portal_access_denials (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,surface varchar(32) NOT NULL,principal_kind varchar(16) NULL,principal_id bigint unsigned NULL,capability_id bigint unsigned NULL,lesson_id bigint unsigned NULL,target_kind varchar(32) NULL,target_id bigint unsigned NULL,reason_code varchar(64) NOT NULL,request_fingerprint_digest char(64) NOT NULL,occurred_at datetime NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY surface_reason(surface,reason_code,occurred_at),KEY principal_time(principal_id,occurred_at)) ENGINE=InnoDB $c"
		); foreach($tables as $sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Portal migration failed: '.$wpdb->last_error);}
	}
	private static function verify_portal_facing_services_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$declared=array('portal_lesson_capability_roots'=>array('id','lesson_id','created_at','created_by'),'portal_public_capabilities'=>array('id','uid','lesson_id','schedule_version_id','subject_student_id','purpose','generation','handle_digest','token_digest','join_target_ciphertext','join_target_nonce','join_target_key_version','join_target_cipher_version','join_target_host','state','active_slot','issued_at','expires_at','consumed_at','consumed_action_event_id','revoked_at','revoked_by','revocation_reason_code','superseded_by_capability_id','reason_code','created_at','created_by'),'portal_public_capability_events'=>array('id','uid','lesson_id','capability_id','event_sequence','event_type','purpose','generation','reason_code','evidence_channel','evidence_reference_digest','recorded_at','created_at','created_by'),'portal_public_capability_commands'=>array('id','uid','command_domain','operation','command_key_digest','command_payload_digest','lesson_id','purpose','expected_capability_id','expected_generation','expected_state','join_target_host','reason_code','result_capability_id','result_state','created_at','created_by'),'portal_public_action_events'=>array('id','uid','capability_id','lesson_id','purpose','action_sequence','action_state','resolved_student_id','confirmation_digest','redemption_key_digest','handoff_target','handoff_reference_id','outcome_reason_code','request_fingerprint_digest','occurred_at','created_at','created_by'),'portal_access_denials'=>array('id','uid','surface','principal_kind','principal_id','capability_id','lesson_id','target_kind','target_id','reason_code','request_fingerprint_digest','occurred_at','created_at'));
		$indexes=array('portal_lesson_capability_roots'=>array('lesson'=>array('lesson_id')),'portal_public_capabilities'=>array('uid'=>array('uid'),'handle_digest'=>array('handle_digest'),'token_digest'=>array('token_digest'),'lesson_purpose_generation'=>array('lesson_id','purpose','generation'),'lesson_purpose_active'=>array('lesson_id','purpose','active_slot'),'lesson_purpose_state'=>array('lesson_id','purpose','state'),'subject_student'=>array('subject_student_id'),'expiry'=>array('expires_at')),'portal_public_capability_events'=>array('uid'=>array('uid'),'lesson_sequence'=>array('lesson_id','event_sequence'),'capability_event'=>array('capability_id','event_type')),'portal_public_capability_commands'=>array('uid'=>array('uid'),'command_key_digest'=>array('command_key_digest'),'lesson_operation'=>array('lesson_id','operation'),'result_capability'=>array('result_capability_id')),'portal_public_action_events'=>array('uid'=>array('uid'),'redemption_key_digest'=>array('redemption_key_digest'),'capability_sequence'=>array('capability_id','action_sequence'),'lesson_action'=>array('lesson_id','action_state'),'capability_action'=>array('capability_id')),'portal_access_denials'=>array('uid'=>array('uid'),'surface_reason'=>array('surface','reason_code','occurred_at'),'principal_time'=>array('principal_id','occurred_at')));
		foreach($declared as $name=>$columns){$physical=$p.$name;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing portal table '.$name);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: portal table engine '.$name);$id=$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'id'");if(!$id||!self::is_bigint_unsigned_type((string)$id->Type)||strtoupper((string)$id->Extra)!=='AUTO_INCREMENT'||$id->Key!=='PRI')throw new \RuntimeException('Migration verification failed: portal identity '.$name);$actual=$wpdb->get_col("SHOW COLUMNS FROM {$physical}",0);foreach($columns as $column)if(!in_array($column,$actual,true))throw new \RuntimeException('Migration verification failed: missing '.$name.'.'.$column);foreach($actual as $column)if(!in_array($column,$columns,true))throw new \RuntimeException('Migration verification failed: undeclared portal column '.$name.'.'.$column);if(in_array($name,array('portal_public_capability_events','portal_public_capability_commands','portal_public_action_events','portal_access_denials'),true)&&$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: append-only portal schema '.$name);}
		foreach($indexes as $table=>$needed)foreach($needed as $index=>$columns)if(!self::has_index_columns($p.$table,$index,in_array($index,array('uid','handle_digest','token_digest','command_key_digest','redemption_key_digest','capability_sequence','lesson_purpose_generation','lesson_purpose_active','lesson'),true),$columns))throw new \RuntimeException('Migration verification failed: portal index '.$table.'.'.$index);
		foreach(array('portal_public_capabilities'=>array('handle_digest','token_digest'),'portal_public_capability_events'=>array('evidence_reference_digest'),'portal_public_capability_commands'=>array('command_key_digest','command_payload_digest'),'portal_public_action_events'=>array('redemption_key_digest','request_fingerprint_digest'),'portal_access_denials'=>array('request_fingerprint_digest')) as $table=>$columns)foreach($columns as $column){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '{$column}'");if(!$row||strtolower((string)$row->Type)!=='char(64)'||$row->Null!=='NO')throw new \RuntimeException('Migration verification failed: digest shape '.$table.'.'.$column);}
		if($wpdb->get_var("SELECT COUNT(*) FROM {$p}portal_public_capabilities WHERE active_slot=1 AND state<>'active'")>0)throw new \RuntimeException('Migration verification failed: active capability state');if($wpdb->get_var("SELECT COUNT(*) FROM {$p}portal_public_capabilities WHERE consumed_at IS NOT NULL AND consumed_action_event_id IS NULL")>0)throw new \RuntimeException('Migration verification failed: incomplete capability consumption');if($wpdb->get_var("SELECT COUNT(*) FROM {$p}portal_public_action_events e LEFT JOIN {$p}portal_public_capabilities c ON c.id=e.capability_id WHERE e.capability_id IS NOT NULL AND c.id IS NULL")>0)throw new \RuntimeException('Migration verification failed: orphan portal action');
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$p.'portal_actions'))===$p.'portal_actions')throw new \RuntimeException('Migration verification failed: legacy portal actions are forbidden');
		$operator=array('phase_w_declared_default','operator_decision','operator_recorded_error','operator_suspected_leak','operator_reschedule_rotation','operator_cancellation_rotation','operator_archive_rotation');$exception=array('portal_vocabulary_member_not_allowed','portal_parent_not_declared','portal_parent_not_live','portal_principal_required','portal_principal_unresolved','portal_principal_ambiguous','portal_principal_kind_not_permitted','portal_object_not_found','portal_object_not_owned','portal_object_not_portal_visible','portal_upstream_aggregate_invalid','portal_capability_unknown','portal_capability_handle_malformed','portal_capability_signature_invalid','portal_capability_expired','portal_capability_revoked','portal_capability_superseded','portal_capability_consumed','portal_capability_purpose_mismatch','portal_capability_stale_schedule','portal_capability_expiry_missing','portal_capability_ttl_not_allowed','portal_capability_binding_mismatch','portal_capability_generation_conflict','portal_join_target_not_allowlisted','portal_join_target_unavailable','portal_join_target_not_declared','portal_absence_window_closed','portal_absence_outcome_final','portal_absence_late_evidence','portal_absence_submission_pending','portal_confirmation_required','portal_confirmation_invalid','command_replay_conflict','portal_rate_limited','portal_route_disabled');foreach((array)$wpdb->get_results("SELECT reason_code FROM {$p}portal_public_capabilities WHERE reason_code IS NOT NULL") as $row)if(!in_array((string)$row->reason_code,$operator,true))throw new \RuntimeException('Migration verification failed: capability reason context');foreach((array)$wpdb->get_results("SELECT event_type,reason_code FROM {$p}portal_public_capability_events WHERE reason_code IS NOT NULL") as $row){$set=in_array((string)$row->event_type,array('minted','rotated','revoked'),true)?$operator:$exception;if(!in_array((string)$row->reason_code,$set,true))throw new \RuntimeException('Migration verification failed: capability event reason context');}foreach((array)$wpdb->get_results("SELECT operation,purpose,reason_code,result_state FROM {$p}portal_public_capability_commands") as $row){$purpose=(string)$row->purpose;if(!in_array($purpose,array('lesson_join','lesson_absence','unknown'),true))throw new \RuntimeException('Migration verification failed: capability command purpose context');$state=(string)$row->result_state;if(!in_array($state,array('active','revoked','superseded','consumed','refused'),true))throw new \RuntimeException('Migration verification failed: capability command result state');$set=$state==='refused'?$exception:(in_array((string)$row->operation,array('mint','revoke','rotate'),true)?$operator:$exception);if($row->reason_code===null||!in_array((string)$row->reason_code,$set,true))throw new \RuntimeException('Migration verification failed: capability command reason context');}
	}
	private static function install_teacher_onboarding_lifecycle(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		dbDelta( self::dbdelta_sql( "CREATE TABLE {$p}teacher_onboarding_states (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,state varchar(32) NOT NULL,readiness_state varchar(32) NOT NULL,profile_state varchar(24) NOT NULL DEFAULT 'incomplete',availability_state varchar(24) NOT NULL DEFAULT 'incomplete',agreement_state varchar(24) NOT NULL DEFAULT 'not_required',submitted_at datetime NULL,reviewed_at datetime NULL,reviewed_by bigint unsigned NULL,review_reason_code varchar(191) NULL,activated_at datetime NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY teacher_id(teacher_id),KEY state(state),KEY readiness_state(readiness_state)) ENGINE=InnoDB $c" ) );
		dbDelta( self::dbdelta_sql( "CREATE TABLE {$p}teacher_onboarding_events (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,event_sequence bigint unsigned NOT NULL,from_state varchar(32) NULL,to_state varchar(32) NOT NULL,reason_code varchar(191) NULL,actor_type varchar(16) NOT NULL,actor_id bigint unsigned NULL,occurred_at datetime NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY teacher_sequence(teacher_id,event_sequence),KEY teacher_id(teacher_id),KEY to_state(to_state),KEY occurred_at(occurred_at)) ENGINE=InnoDB $c" ) );
	}
	private static function verify_teacher_onboarding_lifecycle_schema(): void {
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		foreach ( array( 'teacher_onboarding_states', 'teacher_onboarding_events' ) as $table ) if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $p . $table ) ) !== $p . $table ) throw new \RuntimeException( 'Migration verification failed: missing ' . $table );
		foreach ( array( 'profile_state', 'availability_state', 'agreement_state', 'submitted_at', 'reviewed_at', 'reviewed_by', 'review_reason_code', 'activated_at' ) as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$p}teacher_onboarding_states LIKE '{$column}'" ) ) throw new \RuntimeException( 'Migration verification failed: missing teacher_onboarding_states.' . $column );
		foreach ( array( 'teacher_id', 'event_sequence', 'from_state', 'to_state', 'reason_code', 'actor_type', 'actor_id', 'occurred_at', 'created_at' ) as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$p}teacher_onboarding_events LIKE '{$column}'" ) ) throw new \RuntimeException( 'Migration verification failed: missing teacher_onboarding_events.' . $column );
		if ( $wpdb->get_row( "SHOW COLUMNS FROM {$p}teacher_onboarding_events LIKE 'updated_at'" ) ) throw new \RuntimeException( 'Migration verification failed: onboarding events must be append-only' );
	}

	/** Provider-neutral customer checkout-session authority. */
	private static function install_checkout_session_authority(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $collate=$wpdb->get_charset_collate();
		dbDelta( self::dbdelta_sql( "CREATE TABLE {$p}checkout_sessions (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			student_id bigint unsigned NOT NULL,
			offer_id bigint unsigned NOT NULL,
			obligation_id bigint unsigned NOT NULL,
			amount_minor bigint unsigned NOT NULL,
			currency char(3) NOT NULL,
			state varchar(16) NOT NULL,
			active_slot tinyint unsigned NULL,
			request_key_digest char(64) NOT NULL,
			provider_key varchar(24) NOT NULL,
			provider_mode varchar(8) NOT NULL DEFAULT 'test',
			provider_reference_digest char(64) NULL,
			created_at datetime NOT NULL,
			created_by bigint unsigned NOT NULL,
			expires_at datetime NULL,
			closed_at datetime NULL,
			close_reason varchar(32) NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY request_key_digest(request_key_digest),
			UNIQUE KEY obligation_active(obligation_id,active_slot),
			KEY student_state(student_id,state),
			KEY provider_reference(provider_key,provider_reference_digest)
		) ENGINE=InnoDB $collate" ) );
	}
	private static function verify_checkout_session_authority_schema(): void {
		global $wpdb; $table=$wpdb->prefix.'dzn_checkout_sessions';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing checkout_sessions');
		// `provider_mode` belongs to migration 070. The historical 036 verifier must remain valid
		// long enough for an existing schema-58 database to reach that additive migration.
		foreach(array('uid','student_id','offer_id','obligation_id','amount_minor','currency','state','active_slot','request_key_digest','provider_key','provider_reference_digest','created_at','created_by','expires_at','closed_at','close_reason') as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: checkout session '.$column);
		if(!self::has_index_columns($table,'obligation_active',true,array('obligation_id','active_slot')))throw new \RuntimeException('Migration verification failed: checkout active-session uniqueness');
		foreach(array('stripe_session_id','checkout_url','client_secret','provider_payload','provider_reference') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$forbidden}'"))throw new \RuntimeException('Migration verification failed: raw/provider-specific checkout storage forbidden');
	}

	/**
	 * Schema 070: mode isolation for customer Checkout and durable Stripe live-activation evidence.
	 *
	 * Additive only. Existing Checkout sessions receive the safe historical default `test`, so a live
	 * event can never be attributed to a historical test session. No commercial evidence, settlement or
	 * payment record is rewritten. The activation table is append-only and carries no credential.
	 */
	private static function install_stripe_live_mode(): void {
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		foreach(array('checkout_sessions','intro_checkout_sessions') as $table){
			$physical=$p.$table;
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'provider_mode'")){
				if($wpdb->query("ALTER TABLE {$physical} ADD COLUMN provider_mode varchar(8) NOT NULL DEFAULT 'test' AFTER provider_key")===false)
					throw new \RuntimeException('Stripe live-mode migration failed: '.$table.'.provider_mode');
			}
			if($wpdb->query("UPDATE {$physical} SET provider_mode='test' WHERE provider_mode NOT IN ('test','live') OR provider_mode=''")===false)
				throw new \RuntimeException('Stripe live-mode migration failed: historical mode default');
		}
		dbDelta(self::dbdelta_sql("CREATE TABLE {$p}stripe_live_activation_events (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			event_type varchar(24) NOT NULL,
			reason_code varchar(64) NOT NULL,
			account_id bigint unsigned NULL,
			readiness_digest char(64) NULL,
			actor_id bigint unsigned NULL,
			occurred_at datetime NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			KEY event_time(event_type,occurred_at),
			KEY account_id(account_id)
		) ENGINE=InnoDB $c"));
		if($wpdb->last_error!=='')throw new \RuntimeException('Stripe live-mode migration failed: activation evidence');
	}
	private static function verify_stripe_live_mode_schema(): void {
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array('checkout_sessions','intro_checkout_sessions') as $table){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);
			$column=$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'provider_mode'");
			if(!$column||strtolower((string)$column->Type)!=='varchar(8)'||$column->Null!=='NO')throw new \RuntimeException('Migration verification failed: '.$table.'.provider_mode');
			if((int)$wpdb->get_var("SELECT COUNT(*) FROM {$physical} WHERE provider_mode NOT IN ('test','live')")!==0)throw new \RuntimeException('Migration verification failed: '.$table.' mode isolation');
		}
		$table=$p.'stripe_live_activation_events';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing stripe_live_activation_events');
		foreach(array('uid','event_type','reason_code','account_id','readiness_digest','actor_id','occurred_at','created_at') as $column)
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: live activation '.$column);
		if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: live activation evidence must be append-only');
		foreach(array('sk_live_','whsec_','ciphertext','nonce','secret') as $forbidden)
			if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '%{$forbidden}%'"))throw new \RuntimeException('Migration verification failed: live activation storage must not hold credentials');
	}

	private static function install_provider_reference_vault(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $collate=$wpdb->get_charset_collate();
		dbDelta( self::dbdelta_sql( "CREATE TABLE {$p}provider_projection_secrets (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			mapping_kind varchar(24) NOT NULL,
			mapping_id bigint unsigned NOT NULL,
			key_version varchar(32) NOT NULL,
			cipher_version varchar(32) NOT NULL,
			nonce varchar(64) NOT NULL,
			ciphertext text NOT NULL,
			state varchar(16) NOT NULL,
			active_slot tinyint unsigned NULL,
			created_at datetime NOT NULL,
			created_by bigint unsigned NOT NULL,
			retired_at datetime NULL,
			retired_by bigint unsigned NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY mapping_slot(mapping_kind,mapping_id,active_slot),
			KEY mapping_lookup(mapping_kind,mapping_id,state)
		) ENGINE=InnoDB $collate" ) );
	}
	private static function verify_provider_reference_vault_schema(): void {
		global $wpdb; $table=$wpdb->prefix.'dzn_provider_projection_secrets';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing provider_projection_secrets');
		foreach(array('uid','mapping_kind','mapping_id','key_version','cipher_version','nonce','ciphertext','state','active_slot','created_at','created_by','retired_at','retired_by') as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: provider projection secret '.$column);
		if(!self::has_index_columns($table,'mapping_slot',true,array('mapping_kind','mapping_id','active_slot')))throw new \RuntimeException('Migration verification failed: provider projection secret active slot');
		foreach(array('provider_object_reference','join_uri_reference','access_token','refresh_token','client_secret') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$forbidden}'"))throw new \RuntimeException('Migration verification failed: raw provider reference column forbidden');
	}
	/**
	 * Bounded, append-audited storage for a canonical student's account-claim invitation.
	 *
	 * This deliberately contains a one-way digest only. Issuance and claim routing are added by
	 * later slices; installing this migration alone cannot create a claimable invitation.
	 */
	private static function install_student_account_claim_invitation_authority(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}student_account_claim_invitations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,student_id bigint unsigned NOT NULL,state varchar(16) NOT NULL,current_generation int unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,claimed_at datetime NULL,claimed_principal_id bigint unsigned NULL,revoked_at datetime NULL,revoked_by bigint unsigned NULL,revocation_reason_code varchar(64) NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY student_id(student_id),KEY state(state),KEY claimed_principal_id(claimed_principal_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}student_account_claim_generations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,invitation_id bigint unsigned NOT NULL,generation_number int unsigned NOT NULL,state varchar(16) NOT NULL,active_slot tinyint unsigned NULL,token_digest char(64) NOT NULL,command_digest char(64) NOT NULL,issued_at datetime NOT NULL,issued_by bigint unsigned NOT NULL,expires_at datetime NOT NULL,claimed_at datetime NULL,claimed_principal_id bigint unsigned NULL,revoked_at datetime NULL,revoked_by bigint unsigned NULL,superseded_at datetime NULL,replacement_reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY invitation_generation(invitation_id,generation_number),UNIQUE KEY invitation_active(invitation_id,active_slot),UNIQUE KEY token_digest(token_digest),UNIQUE KEY command_digest(command_digest),KEY state_expiry(state,expires_at),KEY claimed_principal_id(claimed_principal_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}student_account_claim_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,invitation_id bigint unsigned NOT NULL,generation_id bigint unsigned NULL,event_sequence int unsigned NOT NULL,event_type varchar(24) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,reason_code varchar(64) NULL,principal_user_id bigint unsigned NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY invitation_sequence(invitation_id,event_sequence),KEY generation_id(generation_id),KEY principal_user_id(principal_user_id),KEY occurred_at(occurred_at)) ENGINE=InnoDB $c"
		);
		foreach($tables as $sql)dbDelta(self::dbdelta_sql($sql));
	}
	private static function verify_student_account_claim_invitation_schema(): void {
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$declared=array(
			'student_account_claim_invitations'=>array('uid','student_id','state','current_generation','created_at','created_by','updated_at','updated_by','claimed_at','claimed_principal_id','revoked_at','revoked_by','revocation_reason_code'),
			'student_account_claim_generations'=>array('uid','invitation_id','generation_number','state','active_slot','token_digest','command_digest','issued_at','issued_by','expires_at','claimed_at','claimed_principal_id','revoked_at','revoked_by','superseded_at','replacement_reason_code','created_at','created_by','updated_at','updated_by'),
			'student_account_claim_events'=>array('uid','invitation_id','generation_id','event_sequence','event_type','from_state','to_state','reason_code','principal_user_id','occurred_at','recorded_at','recorded_by','created_at','created_by')
		);
		foreach($declared as $name=>$columns){$table=$p.$name;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing '.$name);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: claim table engine '.$name);foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$name.'.'.$column);}
		$generation=$p.'student_account_claim_generations';$events=$p.'student_account_claim_events';
		if(!self::has_index_columns($generation,'invitation_generation',true,array('invitation_id','generation_number'))||!self::has_index_columns($generation,'invitation_active',true,array('invitation_id','active_slot'))||!self::has_index_columns($generation,'token_digest',true,array('token_digest'))||!self::has_index_columns($generation,'command_digest',true,array('command_digest')))throw new \RuntimeException('Migration verification failed: claim generation uniqueness');
		if(!self::has_index_columns($p.'student_account_claim_invitations','student_id',true,array('student_id'))||!self::has_index_columns($events,'invitation_sequence',true,array('invitation_id','event_sequence')))throw new \RuntimeException('Migration verification failed: claim invitation authority uniqueness');
		$digest=$wpdb->get_row("SHOW COLUMNS FROM {$generation} LIKE 'token_digest'");$command=$wpdb->get_row("SHOW COLUMNS FROM {$generation} LIKE 'command_digest'");if(!$digest||!$command||strtolower((string)$digest->Type)!=='char(64)'||strtolower((string)$command->Type)!=='char(64)'||$digest->Null!=='NO'||$command->Null!=='NO')throw new \RuntimeException('Migration verification failed: claim digest shape');
		foreach(array('token','secret','raw_token','plaintext_token') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$generation} LIKE '{$forbidden}'"))throw new \RuntimeException('Migration verification failed: reusable claim secret storage forbidden');
		if($wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: claim events must be append-only');
		if($wpdb->get_var("SELECT COUNT(*) FROM {$generation} WHERE active_slot=1 AND state<>'active'")>0)throw new \RuntimeException('Migration verification failed: claim active slot state');
		if($wpdb->get_var("SELECT COUNT(*) FROM {$generation} WHERE state='claimed' AND (claimed_at IS NULL OR claimed_principal_id IS NULL)")>0)throw new \RuntimeException('Migration verification failed: incomplete claim consumption');
	}

	/** Schema 38: append-only AUD and toman operational cashbook, separate from Stripe and teacher payability. */
	private static function install_operational_cashbook_authority():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}finance_cash_accounts (id bigint unsigned NOT NULL AUTO_INCREMENT,account_key varchar(24) NOT NULL,display_name varchar(80) NOT NULL,currency char(3) NOT NULL,minor_digits tinyint unsigned NOT NULL,active tinyint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY account_key(account_key)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_cash_transactions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,account_id bigint unsigned NOT NULL,account_key varchar(24) NOT NULL,currency char(3) NOT NULL,transaction_date date NOT NULL,transaction_kind varchar(24) NOT NULL,direction smallint NOT NULL,amount_minor bigint unsigned NOT NULL,category varchar(100) NULL,description text NOT NULL,transfer_id bigint unsigned NULL,transfer_leg varchar(16) NULL,opening_slot tinyint unsigned NULL,reverses_transaction_id bigint unsigned NULL,reason_code varchar(64) NULL,evidence_channel varchar(32) NOT NULL,evidence_reference varchar(191) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,rule_version varchar(48) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY transfer_leg(transfer_id,transfer_leg),UNIQUE KEY account_opening(account_id,opening_slot),UNIQUE KEY reverses_transaction(reverses_transaction_id),KEY account_date(account_id,transaction_date,id),KEY account_kind_date(account_id,transaction_kind,transaction_date),KEY transfer_id(transfer_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_cash_transfers (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,transfer_kind varchar(16) NOT NULL,transaction_date date NOT NULL,source_account_key varchar(24) NOT NULL,destination_account_key varchar(24) NOT NULL,source_currency char(3) NOT NULL,source_amount_minor bigint unsigned NOT NULL,destination_currency char(3) NOT NULL,destination_amount_minor bigint unsigned NOT NULL,rate_tom_per_aud decimal(20,8) NOT NULL,description text NOT NULL,reverses_transfer_id bigint unsigned NULL,evidence_channel varchar(32) NOT NULL,evidence_reference varchar(191) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reverses_transfer(reverses_transfer_id),KEY transfer_date(transaction_date),KEY transfer_kind(transfer_kind)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_cash_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,result_type varchar(24) NOT NULL,result_id bigint unsigned NOT NULL,result_state varchar(24) NOT NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY operation(operation),KEY result_id(result_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_cash_reconciliations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,account_id bigint unsigned NOT NULL,account_key varchar(24) NOT NULL,currency char(3) NOT NULL,as_of_date date NOT NULL,system_balance_minor bigint NOT NULL,statement_balance_minor bigint NOT NULL,difference_minor bigint NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference varchar(191) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY account_date(account_id,as_of_date,id)) ENGINE=InnoDB $c"
		);
		foreach($tables as$sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Operational cashbook migration failed: '.$wpdb->last_error);}
		$now=gmdate('Y-m-d H:i:s');
		foreach(array(array('australia','Australia account','AUD',2),array('iran','Iran account','TOM',0)) as$account){$wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$p}finance_cash_accounts (account_key,display_name,currency,minor_digits,active,created_at,created_by) VALUES (%s,%s,%s,%d,1,%s,0)",$account[0],$account[1],$account[2],$account[3],$now));if($wpdb->last_error!=='')throw new \RuntimeException('Operational cashbook account seed failed: '.$wpdb->last_error);}
	}
	/**
	 * Schema 90: source provenance for automated operational cashbook entries.
	 *
	 * Additive only. Each automated or invoice-linked ledger row keeps its source identity,
	 * gross/fee/net breakdown and invoice metadata here. The ledger itself remains append-only.
	 */
	private static function install_finance_cashbook_automation():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$sql="CREATE TABLE {$p}finance_cash_source_links (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,source_domain varchar(32) NOT NULL,source_type varchar(32) NOT NULL,source_uid varchar(191) NOT NULL,leg varchar(16) NOT NULL,transaction_id bigint unsigned NOT NULL,gross_minor bigint unsigned NULL,fee_minor bigint unsigned NULL,net_minor bigint unsigned NULL,fee_state varchar(16) NOT NULL DEFAULT 'known',counterparty varchar(191) NULL,invoice_reference varchar(191) NULL,due_date date NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY source_leg(source_domain,source_uid,leg),KEY transaction_id(transaction_id),KEY invoice_reference(invoice_reference),KEY due_date(due_date)) ENGINE=InnoDB $c";
		dbDelta(self::dbdelta_sql($sql));
		if($wpdb->last_error!=='')throw new \RuntimeException('Finance cashbook automation migration failed: '.$wpdb->last_error);
	}
	private static function verify_finance_cashbook_automation_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';$table=$p.'finance_cash_source_links';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing finance_cash_source_links');
		if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: finance cash source links engine');
		foreach(array('uid','source_domain','source_type','source_uid','leg','transaction_id','gross_minor','fee_minor','net_minor','fee_state','counterparty','invoice_reference','due_date','created_at','created_by') as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing finance_cash_source_links.'.$column);
		if(!self::has_index_columns($table,'source_leg',true,array('source_domain','source_uid','leg')))throw new \RuntimeException('Migration verification failed: finance cash source link idempotency');
		$invalid=$wpdb->get_var("SELECT count(*) FROM {$table} link LEFT JOIN {$p}finance_cash_transactions tx ON tx.id=link.transaction_id WHERE tx.id IS NULL OR link.source_domain NOT IN ('commercial','intro_payment','teacher_statement','manual') OR link.leg NOT IN ('payment','fee') OR link.fee_state NOT IN ('known','pending') OR link.gross_minor IS NULL OR link.net_minor IS NULL OR (link.leg='payment' AND link.net_minor<>link.gross_minor-COALESCE(link.fee_minor,0)) OR (link.leg='fee' AND (link.fee_minor IS NULL OR link.fee_minor<1 OR link.net_minor<>link.fee_minor))");
		if((int)$invalid!==0)throw new \RuntimeException('Migration verification failed: invalid finance cash source link facts');
	}
	private static function verify_operational_cashbook_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
			$declared=array('finance_cash_accounts'=>array('account_key','display_name','currency','minor_digits','active'),'finance_cash_transactions'=>array('uid','account_id','account_key','currency','transaction_date','transaction_kind','direction','amount_minor','description','transfer_id','transfer_leg','opening_slot','reverses_transaction_id','evidence_channel','evidence_reference','evidence_reference_digest','recorded_at','recorded_by','rule_version'),'finance_cash_transfers'=>array('uid','transfer_kind','source_account_key','destination_account_key','source_currency','source_amount_minor','destination_currency','destination_amount_minor','rate_tom_per_aud','reverses_transfer_id','evidence_reference','evidence_reference_digest'),'finance_cash_commands'=>array('command_domain','operation','command_key_digest','command_payload_digest','result_type','result_id','result_state'),'finance_cash_reconciliations'=>array('account_id','as_of_date','system_balance_minor','statement_balance_minor','difference_minor','evidence_reference','evidence_reference_digest'));
		foreach($declared as$name=>$columns){$table=$p.$name;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing '.$name);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: cashbook table engine '.$name);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$name.'.'.$column);}
		$accounts=(array)$wpdb->get_results("SELECT account_key,currency,minor_digits,active FROM {$p}finance_cash_accounts ORDER BY account_key");$expected=array('australia'=>array('AUD',2),'iran'=>array('TOM',0));if(count($accounts)!==2)throw new \RuntimeException('Migration verification failed: exactly two operating cash accounts are declared');foreach($accounts as$row)if(!isset($expected[$row->account_key])||$expected[$row->account_key]!==array((string)$row->currency,(int)$row->minor_digits)||(int)$row->active!==1)throw new \RuntimeException('Migration verification failed: operating cash account identity or currency');
			if(!self::has_index_columns($p.'finance_cash_commands','command_key_digest',true,array('command_key_digest'))||!self::has_index_columns($p.'finance_cash_transactions','reverses_transaction',true,array('reverses_transaction_id'))||!self::has_index_columns($p.'finance_cash_transfers','reverses_transfer',true,array('reverses_transfer_id'))||!self::has_index_columns($p.'finance_cash_transactions','account_opening',true,array('account_id','opening_slot')))throw new \RuntimeException('Migration verification failed: cashbook idempotency or reversal uniqueness');
			$broken=$wpdb->get_var("SELECT count(*) FROM {$p}finance_cash_transfers transfer LEFT JOIN {$p}finance_cash_transactions src_leg ON src_leg.transfer_id=transfer.id AND src_leg.transfer_leg='source' LEFT JOIN {$p}finance_cash_transactions dst_leg ON dst_leg.transfer_id=transfer.id AND dst_leg.transfer_leg='destination' WHERE src_leg.id IS NULL OR dst_leg.id IS NULL OR (SELECT COUNT(*) FROM {$p}finance_cash_transactions all_legs WHERE all_legs.transfer_id=transfer.id)<>2 OR transfer.transfer_kind NOT IN ('conversion','reversal') OR src_leg.account_key<>transfer.source_account_key OR dst_leg.account_key<>transfer.destination_account_key OR src_leg.currency<>transfer.source_currency OR dst_leg.currency<>transfer.destination_currency OR src_leg.amount_minor<>transfer.source_amount_minor OR dst_leg.amount_minor<>transfer.destination_amount_minor OR src_leg.transaction_date<>transfer.transaction_date OR dst_leg.transaction_date<>transfer.transaction_date OR (transfer.transfer_kind='conversion' AND (src_leg.direction<>-1 OR dst_leg.direction<>1 OR src_leg.transaction_kind<>'transfer_out' OR dst_leg.transaction_kind<>'transfer_in' OR transfer.reverses_transfer_id IS NOT NULL)) OR (transfer.transfer_kind='reversal' AND (src_leg.direction<>1 OR dst_leg.direction<>-1 OR src_leg.transaction_kind<>'reversal' OR dst_leg.transaction_kind<>'reversal' OR transfer.reverses_transfer_id IS NULL))");if((int)$broken!==0)throw new \RuntimeException('Migration verification failed: unpaired cashbook conversion or reversal');
			$invalid=$wpdb->get_var("SELECT count(*) FROM {$p}finance_cash_transactions tx LEFT JOIN {$p}finance_cash_accounts account ON account.id=tx.account_id LEFT JOIN {$p}finance_cash_transactions original ON original.id=tx.reverses_transaction_id WHERE account.id IS NULL OR account.account_key<>tx.account_key OR account.currency<>tx.currency OR tx.amount_minor<1 OR tx.direction NOT IN (-1,1) OR tx.transaction_kind NOT IN ('income','expense','opening_balance','balance_adjustment','transfer_out','transfer_in','reversal') OR (tx.transaction_kind='opening_balance' AND (tx.opening_slot IS NULL OR tx.opening_slot<>1)) OR (tx.transaction_kind<>'opening_balance' AND tx.opening_slot IS NOT NULL) OR (tx.transfer_id IS NULL AND tx.transfer_leg IS NOT NULL) OR (tx.transfer_id IS NOT NULL AND tx.transfer_leg NOT IN ('source','destination')) OR (tx.transaction_kind='reversal' AND tx.transfer_id IS NULL AND (original.id IS NULL OR original.transfer_id IS NOT NULL OR original.transaction_kind='reversal' OR original.account_id<>tx.account_id OR original.amount_minor<>tx.amount_minor OR original.direction<>-tx.direction)) OR (tx.transaction_kind<>'reversal' AND tx.reverses_transaction_id IS NOT NULL)");if((int)$invalid!==0)throw new \RuntimeException('Migration verification failed: invalid cashbook transaction facts');
			$multipleOpenings=$wpdb->get_var("SELECT count(*) FROM (SELECT account_id FROM {$p}finance_cash_transactions WHERE transaction_kind='opening_balance' GROUP BY account_id HAVING count(*)>1) openings");if((int)$multipleOpenings!==0)throw new \RuntimeException('Migration verification failed: more than one cashbook opening balance for an account');
			$invalidReversals=$wpdb->get_var("SELECT count(*) FROM {$p}finance_cash_transfers reversal LEFT JOIN {$p}finance_cash_transfers original ON original.id=reversal.reverses_transfer_id WHERE reversal.transfer_kind='reversal' AND (original.id IS NULL OR original.transfer_kind<>'conversion' OR original.source_amount_minor<>reversal.source_amount_minor OR original.destination_amount_minor<>reversal.destination_amount_minor OR original.rate_tom_per_aud<>reversal.rate_tom_per_aud)");if((int)$invalidReversals!==0)throw new \RuntimeException('Migration verification failed: invalid cashbook transfer reversal');
			$invalidReconciliation=$wpdb->get_var("SELECT count(*) FROM {$p}finance_cash_reconciliations WHERE difference_minor<>system_balance_minor-statement_balance_minor");if((int)$invalidReconciliation!==0)throw new \RuntimeException('Migration verification failed: invalid cashbook reconciliation difference');
			$invalidCommands=$wpdb->get_var("SELECT count(*) FROM {$p}finance_cash_commands command_row LEFT JOIN {$p}finance_cash_transactions tx ON command_row.result_type='transaction' AND tx.id=command_row.result_id LEFT JOIN {$p}finance_cash_transfers transfer ON command_row.result_type='transfer' AND transfer.id=command_row.result_id LEFT JOIN {$p}finance_cash_reconciliations reconciliation ON command_row.result_type='reconciliation' AND reconciliation.id=command_row.result_id WHERE command_row.command_domain<>'academy_cashbook_v1' OR (command_row.result_type='transaction' AND tx.id IS NULL) OR (command_row.result_type='transfer' AND transfer.id IS NULL) OR (command_row.result_type='reconciliation' AND reconciliation.id IS NULL) OR command_row.result_type NOT IN ('transaction','transfer','reconciliation')");if((int)$invalidCommands!==0)throw new \RuntimeException('Migration verification failed: invalid cashbook command result');
	}

	/**
	 * Schema 049: the single regional student-price authority and consolidated finance settings.
	 *
	 * Additive only. It creates no offer, purchase, payment, lesson, statement or ledger row. On a
	 * live installation it seeds one regional row only where every active standard Course already
	 * agrees on exactly one currency and one amount; a conflicting region is left unset and is
	 * reported for explicit administrator resolution in Finance → Settings.
	 */
	private static function install_finance_administration():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}finance_regional_prices (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,region_code varchar(8) NOT NULL,currency char(3) NOT NULL,standard_amount_minor bigint unsigned NOT NULL,introductory_mode varchar(8) NOT NULL,introductory_amount_minor bigint unsigned NULL,status varchar(16) NOT NULL,active_slot tinyint unsigned NULL,effective_from datetime NOT NULL,effective_until datetime NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY region_active(region_code,active_slot),KEY currency(currency),KEY status(status)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_settings (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,setting_key varchar(64) NOT NULL,setting_type varchar(32) NOT NULL,setting_value mediumtext NOT NULL,setting_version int unsigned NOT NULL,status varchar(16) NOT NULL,active_slot tinyint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY setting_active(setting_key,active_slot),KEY key_version(setting_key,setting_version)) ENGINE=InnoDB $c",
		);
		foreach($tables as $sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Finance administration migration failed: '.$wpdb->last_error);}
		// Seed only where the existing commercial catalogue is unambiguous. The query intentionally
		// excludes introductory and archived Courses: they are not part of the standard price rule.
		$regions=$wpdb->get_results(
			"SELECT price.region_code,MIN(price.currency) currency,MIN(price.amount_minor) amount_minor,COUNT(DISTINCT price.currency) currencies,COUNT(DISTINCT price.amount_minor) amounts
			 FROM {$p}commercial_prices price
			 INNER JOIN {$p}commercial_products product ON product.id=price.product_id AND product.archived_at IS NULL AND product.status='active'
			 INNER JOIN {$p}courses course ON course.id=product.course_id AND course.archived_at IS NULL AND course.status='active' AND course.course_type='standard'
			 WHERE price.active_slot=1 AND price.status='active' AND price.archived_at IS NULL
			 GROUP BY price.region_code"
		) ?: array();
		$now=gmdate('Y-m-d H:i:s');
		foreach($regions as $region){
			if((int)$region->currencies!==1||(int)$region->amounts!==1||(int)$region->amount_minor<1)continue;
			$code=strtoupper((string)$region->region_code);
			if($wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_regional_prices WHERE region_code=%s AND active_slot=1",$code))!==null)continue;
			$wpdb->insert($p.'finance_regional_prices',array(
				'uid'=>\Delnavazan\Platform\Core\Support\Identifier::uid(),'region_code'=>$code,'currency'=>strtoupper((string)$region->currency),
				'standard_amount_minor'=>(int)$region->amount_minor,'introductory_mode'=>'free','introductory_amount_minor'=>null,
				'status'=>'active','active_slot'=>1,'effective_from'=>$now,'effective_until'=>null,'reason_code'=>'phase_finance_administration_seed',
				'created_at'=>$now,'created_by'=>0,'updated_at'=>$now,'updated_by'=>0,
			));
			if($wpdb->last_error!=='')throw new \RuntimeException('Finance administration seed failed: '.$wpdb->last_error);
		}
	}
	private static function verify_finance_administration_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array('finance_regional_prices','finance_settings') as $short){
			$table=$p.$short;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing '.$short);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: '.$short.' must use InnoDB');
			if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'updated_at'")===null)throw new \RuntimeException('Migration verification failed: '.$short.' audit timestamp');
		}
		foreach(array('region_code','currency','standard_amount_minor','introductory_mode','introductory_amount_minor','active_slot','effective_from','effective_until') as $column)
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}finance_regional_prices LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: regional price field '.$column);
		foreach(array('setting_key','setting_type','setting_value','setting_version','active_slot') as $column)
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}finance_settings LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: finance setting field '.$column);
		if(!self::has_index($p.'finance_regional_prices','region_active',true))throw new \RuntimeException('Migration verification failed: one active regional price per region');
		if(!self::has_index($p.'finance_settings','setting_active',true))throw new \RuntimeException('Migration verification failed: one active setting version per key');
		$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}finance_regional_prices WHERE standard_amount_minor<1 OR introductory_mode NOT IN ('free','paid') OR (introductory_mode='paid' AND (introductory_amount_minor IS NULL OR introductory_amount_minor<1)) OR (introductory_mode='free' AND introductory_amount_minor IS NOT NULL)");
		if($invalid!==0)throw new \RuntimeException('Migration verification failed: invalid regional introductory pricing');
	}

	/**
	 * Schema 050: authorised pre-introductory payment obligation and checkout storage.
	 *
	 * Additive only. A row exists only for a paid introductory booking after Teacher acceptance.
	 * Free introductions create no row and never call Stripe. The obligation is separate from the
	 * post-intro commercial obligation authority; provider events reuse the existing verified
	 * Stripe webhook intake.
	 */
	private static function install_intro_payment_authority():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}intro_payment_obligations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(64) NOT NULL,reference_digest char(64) NOT NULL,booking_request_id bigint unsigned NOT NULL,confirmation_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,region_code varchar(8) NOT NULL,currency char(3) NOT NULL,amount_minor bigint unsigned NOT NULL,state varchar(16) NOT NULL,provider_key varchar(24) NOT NULL,paid_at datetime NULL,failed_at datetime NULL,refunded_at datetime NULL,failure_reason_code varchar(64) NULL,version int unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY reference_digest(reference_digest),UNIQUE KEY booking_request_id(booking_request_id),UNIQUE KEY confirmation_id(confirmation_id),KEY student_state(student_id,state),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}intro_checkout_sessions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,intro_obligation_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,state varchar(16) NOT NULL,active_slot tinyint unsigned NULL,request_key_digest char(64) NOT NULL,provider_key varchar(24) NOT NULL,provider_mode varchar(8) NOT NULL DEFAULT 'test',provider_reference_digest char(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,expires_at datetime NULL,closed_at datetime NULL,close_reason varchar(32) NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY request_key_digest(request_key_digest),UNIQUE KEY obligation_active(intro_obligation_id,active_slot),KEY student_state(student_id,state),KEY provider_reference(provider_key,provider_reference_digest)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}intro_payment_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,intro_obligation_id bigint unsigned NOT NULL,provider_key varchar(24) NOT NULL,provider_event_reference_digest char(64) NOT NULL,event_kind varchar(24) NOT NULL,amount_minor bigint unsigned NULL,currency char(3) NULL,provider_occurred_at datetime NULL,result_state varchar(16) NOT NULL,reason_code varchar(64) NULL,recorded_at datetime NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY provider_event(provider_key,provider_event_reference_digest),KEY obligation_time(intro_obligation_id,recorded_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}intro_payment_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(32) NOT NULL,operation varchar(32) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,intro_obligation_id bigint unsigned NOT NULL,result_state varchar(24) NOT NULL,result_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY obligation_operation(intro_obligation_id,operation)) ENGINE=InnoDB $c",
		);
		foreach($tables as $sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Intro payment migration failed: '.$wpdb->last_error);}
	}
	private static function verify_intro_payment_authority_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$spec=array(
			'intro_payment_obligations'=>array('uid','reference_code','reference_digest','booking_request_id','confirmation_id','student_id','teacher_id','course_id','region_code','currency','amount_minor','state','provider_key','paid_at','failed_at','refunded_at','failure_reason_code','version','created_at','created_by','updated_at','updated_by'),
			// `provider_mode` is added and verified by migration 070; migration 050 must still verify
			// an existing pre-070 database before the ordered migration runner reaches 070.
			'intro_checkout_sessions'=>array('uid','intro_obligation_id','student_id','amount_minor','currency','state','active_slot','request_key_digest','provider_key','provider_reference_digest','created_at','created_by','expires_at','closed_at','close_reason'),
			'intro_payment_events'=>array('uid','intro_obligation_id','provider_key','provider_event_reference_digest','event_kind','amount_minor','currency','provider_occurred_at','result_state','reason_code','recorded_at','created_at'),
			'intro_payment_commands'=>array('uid','command_domain','operation','command_key_digest','command_payload_digest','intro_obligation_id','result_state','result_id','created_at','created_by'),
		);
		foreach($spec as $short=>$columns){
			$table=$p.$short;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing '.$short);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: '.$short.' must use InnoDB');
			foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$short.'.'.$column);
			foreach(array('stripe_secret','api_key','card','iban','client_secret','checkout_url','provider_payload') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '%{$forbidden}%'"))throw new \RuntimeException('Migration verification failed: raw provider secret/reference column '.$short.'.'.$forbidden);
			if($wpdb->get_row("SHOW COLUMNS FROM {$table} WHERE Field='provider_reference'"))throw new \RuntimeException('Migration verification failed: raw provider reference column '.$short);
			if(in_array($short,array('intro_payment_events','intro_payment_commands'),true)&&$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: intro payment evidence must be append-only');
		}
		foreach(array(
			array('intro_payment_obligations','reference_digest',true),array('intro_payment_obligations','booking_request_id',true),array('intro_payment_obligations','confirmation_id',true),
			array('intro_checkout_sessions','request_key_digest',true),array('intro_checkout_sessions','obligation_active',true),
			array('intro_payment_events','provider_event',true),array('intro_payment_commands','command_key_digest',true),
		) as $index)if(!self::has_index($p.$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: intro payment index '.$index[1]);
		foreach(array(
			array('intro_payment_obligations','reference_digest'),array('intro_checkout_sessions','request_key_digest'),
			array('intro_payment_events','provider_event_reference_digest'),array('intro_payment_commands','command_key_digest'),
			array('intro_payment_commands','command_payload_digest'),
		) as $digest){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$digest[0]} LIKE '{$digest[1]}'");if(!$row||strtolower((string)$row->Type)!=='char(64)'||$row->Null!=='NO')throw new \RuntimeException('Migration verification failed: intro payment digest width '.$digest[0].'.'.$digest[1]);}
		$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}intro_payment_obligations WHERE amount_minor<1 OR state NOT IN ('pending','paid','failed','expired','refunded','cancelled') OR currency NOT REGEXP '^[A-Z]{3}$'");if($invalid!==0)throw new \RuntimeException('Migration verification failed: invalid intro payment obligation');
	}

	/**
	 * Schema 080: the payment deadline for one paid introductory obligation.
	 *
	 * Additive only. The column is nullable so settled history is untouched; every
	 * pending obligation is backfilled from `min(created_at + 7 days, class start)`
	 * so a pre-migration row can never remain pending forever.
	 */
	private static function install_intro_payment_expiry():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}intro_payment_obligations LIKE 'payment_due_at'")){
			if($wpdb->query("ALTER TABLE {$p}intro_payment_obligations ADD COLUMN payment_due_at datetime NULL AFTER failure_reason_code")===false)throw new \RuntimeException('Intro payment deadline migration failed: '.$wpdb->last_error);
		}
		if($wpdb->query("UPDATE {$p}intro_payment_obligations o INNER JOIN {$p}booking_request_confirmations c ON c.id=o.confirmation_id SET o.payment_due_at=LEAST(DATE_ADD(o.created_at,INTERVAL 7 DAY),c.starts_at_utc) WHERE o.state='pending' AND o.payment_due_at IS NULL")===false)throw new \RuntimeException('Intro payment deadline backfill failed: '.$wpdb->last_error);
		if($wpdb->query("UPDATE {$p}intro_payment_obligations SET payment_due_at=DATE_ADD(created_at,INTERVAL 7 DAY) WHERE state='pending' AND payment_due_at IS NULL")===false)throw new \RuntimeException('Intro payment deadline fallback failed: '.$wpdb->last_error);
	}
	private static function verify_intro_payment_expiry_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}intro_payment_obligations LIKE 'payment_due_at'");
		if(!$row||strtolower((string)$row->Type)!=='datetime'||$row->Null!=='YES')throw new \RuntimeException('Migration verification failed: intro payment deadline column');
		$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}intro_payment_obligations WHERE state='pending' AND payment_due_at IS NULL");
		if($invalid!==0)throw new \RuntimeException('Migration verification failed: pending intro payment obligation without a deadline');
	}

	/**
	 * Schema 086: the cumulative refunded amount of one paid introductory obligation.
	 *
	 * Additive only. `state` keeps its bounded vocabulary: a partial refund leaves the obligation
	 * `paid` (the captured payment is still the governing fact) and records how much of it has been
	 * refunded, so a later refund can be measured against the remaining balance and an over-refund is
	 * refused instead of silently closing the obligation. A fully refunded obligation is backfilled so
	 * `refunded_amount_minor` equals the captured amount for every pre-migration row.
	 */
	private static function install_intro_payment_reconciliation():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}intro_payment_obligations LIKE 'refunded_amount_minor'")){
			if($wpdb->query("ALTER TABLE {$p}intro_payment_obligations ADD COLUMN refunded_amount_minor bigint unsigned NOT NULL DEFAULT 0 AFTER refunded_at")===false)throw new \RuntimeException('Intro payment refunded amount migration failed: '.$wpdb->last_error);
		}
		if($wpdb->query("UPDATE {$p}intro_payment_obligations SET refunded_amount_minor=amount_minor WHERE state='refunded' AND refunded_amount_minor<amount_minor")===false)throw new \RuntimeException('Intro payment refunded amount backfill failed: '.$wpdb->last_error);
	}
	private static function verify_intro_payment_reconciliation_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}intro_payment_obligations LIKE 'refunded_amount_minor'");
		if(!$row||preg_match('/^bigint\(\d+\) unsigned$/',strtolower((string)$row->Type))!==1||$row->Null!=='NO'||strtolower((string)$row->Default)!=='0')throw new \RuntimeException('Migration verification failed: intro payment refunded amount column');
		$overRefunded=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}intro_payment_obligations WHERE refunded_amount_minor>amount_minor");
		if($overRefunded!==0)throw new \RuntimeException('Migration verification failed: intro payment refunded amount exceeds the captured amount');
		$partialMarkedFull=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}intro_payment_obligations WHERE state='refunded' AND refunded_amount_minor<>amount_minor");
		if($partialMarkedFull!==0)throw new \RuntimeException('Migration verification failed: refunded intro payment obligation must record its full captured amount');
	}

	/**
	 * Schema 052: the Student's pre-offer plan choice and convergent activation targets.
	 *
	 * Additive only. No existing offer, obligation, settlement, Term, Lesson, schedule or
	 * activation job is rewritten. The activation columns let a later verified settlement raise
	 * the materialisation target without losing it when a worker completes an earlier target.
	 */
	private static function install_payment_plan_choice():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$table=$p.'post_intro_plan_choices';
		dbDelta(self::dbdelta_sql("CREATE TABLE {$table} (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,preparation_id bigint unsigned NOT NULL,active_slot tinyint unsigned NULL,student_id bigint unsigned NOT NULL,plan_kind varchar(24) NOT NULL,quote_digest char(64) NOT NULL,quoted_amount_due_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,instalment_due_at datetime NULL,policy_version int unsigned NULL,offer_id bigint unsigned NULL,chosen_at datetime NOT NULL,chosen_by bigint unsigned NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY preparation_active(preparation_id,active_slot),UNIQUE KEY offer_id(offer_id),KEY student_id(student_id)) ENGINE=InnoDB $c"));
		if($wpdb->last_error!=='')throw new \RuntimeException('Payment plan choice migration failed: '.$wpdb->last_error);
		$jobs=$p.'post_intro_activation_jobs';
		foreach(array('funding_target'=>'smallint unsigned NOT NULL DEFAULT 0','funding_materialised'=>'smallint unsigned NOT NULL DEFAULT 0') as $column=>$definition){
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$jobs} LIKE '{$column}'")){
				if($wpdb->query("ALTER TABLE {$jobs} ADD COLUMN {$column} {$definition} AFTER checkpoint")===false)throw new \RuntimeException('Payment plan activation migration failed: '.$column);
			}
		}
	}
	private static function verify_payment_plan_choice_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$table=$p.'post_intro_plan_choices';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing post_intro_plan_choices');
		if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: post_intro_plan_choices must use InnoDB');
		foreach(array('uid','preparation_id','active_slot','student_id','plan_kind','quote_digest','quoted_amount_due_minor','currency','instalment_due_at','policy_version','offer_id','chosen_at','chosen_by','created_at') as $column)
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: plan choice field '.$column);
		foreach(array(array('uid',true,array('uid')),array('preparation_active',true,array('preparation_id','active_slot')),array('offer_id',true,array('offer_id'))) as $index)
			if(!self::has_index_columns($table,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: plan choice index '.$index[0]);
		foreach(array('uid'=>'char(26)','quote_digest'=>'char(64)','currency'=>'char(3)','plan_kind'=>'varchar(24)') as $column=>$type){
			$field=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'");
			if(!$field||strtolower((string)$field->Type)!==$type||$field->Null!=='NO')throw new \RuntimeException('Migration verification failed: plan choice field type '.$column);
		}
		$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE plan_kind NOT IN ('full','two_instalments') OR (quoted_amount_due_minor<1) OR currency NOT REGEXP '^[A-Z]{3}$'");
		if($invalid!==0)throw new \RuntimeException('Migration verification failed: invalid plan choice');
		$jobs=$p.'post_intro_activation_jobs';
		foreach(array('funding_target','funding_materialised') as $column){
			$row=$wpdb->get_row("SHOW COLUMNS FROM {$jobs} LIKE '{$column}'");
			if(!$row||preg_match('/^smallint(?:\(\d+\))? unsigned$/',strtolower(trim((string)$row->Type)))!==1)throw new \RuntimeException('Migration verification failed: activation funding field '.$column);
		}
	}

	/**
	 * Schema 051: reliable provenance for effective-dated teacher rates.
	 *
	 * `rate_origin` distinguishes a global-inherited rate from an explicit teacher or
	 * teacher/course rate. Existing rows are classified only where their recorded evidence
	 * digest proves the historical inherited reference; unknown historical rates stay NULL and
	 * are treated as explicit/unknown rather than silently reinterpreted.
	 */
	private static function install_teacher_rate_origin():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_finance_teacher_rates';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Teacher rate origin migration requires finance_teacher_rates');
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'rate_origin'")){
			if($wpdb->query("ALTER TABLE {$table} ADD COLUMN rate_origin varchar(24) NULL AFTER status")===false)throw new \RuntimeException('Teacher rate origin migration failed');
		}
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'origin_setting_version'")){
			if($wpdb->query("ALTER TABLE {$table} ADD COLUMN origin_setting_version int unsigned NULL AFTER rate_origin")===false)throw new \RuntimeException('Teacher rate origin version migration failed');
		}
		$rows=$wpdb->get_results("SELECT id,teacher_id,effective_from,evidence_reference_digest FROM {$table} WHERE rate_origin IS NULL AND evidence_reference_digest IS NOT NULL")?:array();
		foreach($rows as $row){
			$candidates=array(
				'global_inherited'=>array(
					'finance-settings:inherit-global-rate:'.(int)$row->teacher_id,
					'finance-settings:global-teacher-rate:'.(string)$row->effective_from,
					'finance-settings:resume-global-rate:'.(int)$row->teacher_id,
				),
				'explicit'=>array('finance-settings:teacher-rate:'.(int)$row->teacher_id),
			);
			$classified=null;
			foreach($candidates as $origin=>$references){
				foreach($references as $reference){
					try{$digest=\Delnavazan\Platform\Core\Application\Finance\FinanceIdempotency::evidence($reference);}catch(\Throwable){$digest='';}
					if($digest!==''&&hash_equals((string)$row->evidence_reference_digest,$digest)){$classified=$origin;break 2;}
				}
			}
			if($classified!==null&&$wpdb->update($table,array('rate_origin'=>$classified),array('id'=>(int)$row->id))===false)throw new \RuntimeException('Teacher rate origin classification failed');
		}
	}
	private static function verify_teacher_rate_origin_schema():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_finance_teacher_rates';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing finance_teacher_rates');
		$origin=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'rate_origin'");
		if(!$origin||strtolower((string)$origin->Type)!=='varchar(24)'||$origin->Null!=='YES')throw new \RuntimeException('Migration verification failed: teacher rate origin column');
		$version=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'origin_setting_version'");
		if(!$version||preg_match('/^(?:int|bigint)(?:\(\d+\))? unsigned$/',strtolower(trim((string)$version->Type)))!==1||$version->Null!=='YES')throw new \RuntimeException('Migration verification failed: teacher rate origin setting version');
		$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE rate_origin IS NOT NULL AND rate_origin NOT IN ('global_inherited','explicit')");
		if($invalid!==0)throw new \RuntimeException('Migration verification failed: invalid teacher rate origin');
	}

	private const OPTION = 'dzn_platform_schema_version'; private const LOCK = 'dzn_platform_migration_lock'; private const COMPLETED = 'dzn_platform_completed_migrations';
	private const LOCK_WAIT_SECONDS = 5; private const LOCK_TTL_SECONDS = 900;
	private const CAPABILITY_OPTION = 'dzn_platform_capability_version'; private const CAPABILITY_VERSION = '2a2n';
	private const CAPABILITY_OPTION_O = 'dzn_platform_capability_version_2a2o'; private const CAPABILITY_VERSION_O = '2a2o';
	private const CAPABILITY_OPTION_P = 'dzn_platform_capability_version_2a2p'; private const CAPABILITY_VERSION_P = '2a2p';
	private const CAPABILITY_OPTION_Q = 'dzn_platform_capability_version_2a2q'; private const CAPABILITY_VERSION_Q = '2a2q';
	private const CAPABILITY_OPTION_R1 = 'dzn_platform_capability_version_2a2r1'; private const CAPABILITY_VERSION_R1 = '2a2r1';
	private const CAPABILITY_OPTION_R2 = 'dzn_platform_capability_version_2a2r2'; private const CAPABILITY_VERSION_R2 = '2a2r2';
	private const CAPABILITY_OPTION_V = 'dzn_platform_capability_version_2a2v'; private const CAPABILITY_VERSION_V = '2a2v2';
	private const CAPABILITY_OPTION_T = 'dzn_platform_capability_version_2a2t'; private const CAPABILITY_VERSION_T = '2a2t2';
	private const CAPABILITY_OPTION_CASH = 'dzn_platform_capability_version_cashbook'; private const CAPABILITY_VERSION_CASH = 'cashbook_v1';
	private const CAPABILITY_OPTION_U = 'dzn_platform_capability_version_2a2u'; private const CAPABILITY_VERSION_U = '2a2u';
	private const CAPABILITY_OPTION_W = 'dzn_platform_capability_version_2a2w'; private const CAPABILITY_VERSION_W = '2a2w';
	private const CAPABILITY_OPTION_S = 'dzn_platform_capability_version_2a2s'; private const CAPABILITY_VERSION_S = '2a2s';
	private const CAPABILITY_OPTION_RECORDING = 'dzn_platform_capability_version_recording_archive'; private const CAPABILITY_VERSION_RECORDING = 'recording_archive_v1';
	private const CAPABILITY_OPTION_CONFIGURATION = 'dzn_platform_capability_version_configuration'; private const CAPABILITY_VERSION_CONFIGURATION = 'configuration_v1';
	private static function invalidate_migration_lock_cache(): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::LOCK, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}
	private static function migration_lock_value( string $token, int $at ): string {
		return maybe_serialize( array( 'token' => $token, 'at' => $at ) );
	}
	private static function read_migration_lock_raw(): ?string {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::LOCK ) );
		if ( $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete: '.$wpdb->last_error );
		}
		return $raw === null ? null : (string) $raw;
	}
	private static function try_acquire_migration_lock( string $token ): bool {
		global $wpdb;
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, self::migration_lock_value( $token, time() ) ) );
		if ( $inserted === false || $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete: '.$wpdb->last_error );
		}
		if ( (int) $inserted === 1 ) {
			self::invalidate_migration_lock_cache();
			return true;
		}
		return false;
	}
	private static function delete_migration_lock_if_raw( string $raw ): bool {
		global $wpdb;
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, $raw ) );
		if ( $deleted === false || $wpdb->last_error !== '' ) {
			return false;
		}
		if ( (int) $deleted === 1 ) {
			self::invalidate_migration_lock_cache();
			return true;
		}
		return false;
	}
	private static function migration_session_lock_name(): string {
		global $wpdb;
		$database = defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : '';
		$optionsTable = isset( $wpdb->options ) ? (string) $wpdb->options : ( string ) ( $wpdb->prefix . 'options' );
		return 'dzn_mig_' . substr( hash( 'sha256', $database . '|' . $optionsTable ), 0, 48 );
	}
	private static function try_acquire_migration_session_lock(): bool {
		global $wpdb;
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::migration_session_lock_name() ) );
		if ( (string) $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete: '.$wpdb->last_error );
		}
		return (string) $result === '1';
	}
	private static function session_holds_migration_lock(): bool {
		global $wpdb;
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::migration_session_lock_name() ) );
		if ( (string) $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete: '.$wpdb->last_error );
		}
		return (string) $result === '1';
	}
	private static function release_migration_session_lock(): void {
		global $wpdb;
		try {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::migration_session_lock_name() ) );
		} catch ( \Throwable $exception ) {
			// The database also releases a session lock when its connection ends.
		}
	}
	private static function acquire_migration_lock( string $token ): void {
		$deadline = microtime( true ) + self::LOCK_WAIT_SECONDS;
		$sessionAcquired = false;
		try {
			while ( true ) {
				if ( ! $sessionAcquired ) {
					$sessionAcquired = self::try_acquire_migration_session_lock();
				}
				if ( $sessionAcquired ) {
					if ( self::try_acquire_migration_lock( $token ) ) {
						$raw = self::read_migration_lock_raw();
						$lock = $raw !== null ? maybe_unserialize( $raw ) : null;
						if ( is_array( $lock ) && ( $lock['token'] ?? '' ) === $token ) {
							return;
						}
						throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete' );
					}
					$reclaimed = false;
					$raw = self::read_migration_lock_raw();
					if ( $raw !== null ) {
						$lock = maybe_unserialize( $raw );
						// The named session lock proves the previous owner is not active; the
						// value-matched delete also preserves a row replaced by a concurrent writer.
						if ( is_array( $lock ) && isset( $lock['at'] ) && time() - (int) $lock['at'] >= self::LOCK_TTL_SECONDS ) {
							$reclaimed = self::delete_migration_lock_if_raw( $raw );
						}
					}
					if ( microtime( true ) >= $deadline ) {
						throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete' );
					}
					usleep( $reclaimed ? 50000 : 250000 );
				} else {
					if ( microtime( true ) >= $deadline ) {
						throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete' );
					}
					usleep( 250000 );
				}
			}
		} catch ( \Throwable $exception ) {
			if ( $sessionAcquired ) {
				self::release_migration_session_lock();
			}
			throw $exception;
		}
	}
	private static function refresh_migration_lock( string $token ): void {
		if ( ! self::session_holds_migration_lock() ) {
			throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete' );
		}
		$raw = self::read_migration_lock_raw();
		if ( $raw === null ) {
			throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete' );
		}
		$lock = maybe_unserialize( $raw );
		if ( ! is_array( $lock ) || ( $lock['token'] ?? '' ) !== $token ) {
			throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete' );
		}
		$now = time();
		if ( (int) ( $lock['at'] ?? 0 ) === $now ) {
			return;
		}
		global $wpdb;
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", self::migration_lock_value( $token, $now ), self::LOCK, $raw ) );
		if ( $updated === false || $wpdb->last_error !== '' || (int) $updated !== 1 ) {
			throw new \RuntimeException( 'Migration lock unavailable; schema upgrade did not complete' );
		}
		self::invalidate_migration_lock_cache();
	}
	private static function assert_migration_lock_owned( string $token ): void {
		// Session proof plus value-matched lease ownership must still hold before any
		// progress marker or schema advancement is published.
		self::refresh_migration_lock( $token );
	}
	private static function record_completed_migration( string $token, array $done ): void {
		self::assert_migration_lock_owned( $token );
		$saved = update_option( self::COMPLETED, $done, false );
		if ( $saved === false ) {
			$stored = (array) get_option( self::COMPLETED, array() );
			if ( $stored !== $done ) {
				throw new \RuntimeException( 'Migration verification failed: completed migration marker could not be saved' );
			}
		}
	}
	private static function release_migration_lock( string $token ): void {
		try {
			$raw = self::read_migration_lock_raw();
			if ( $raw !== null ) {
				$lock = maybe_unserialize( $raw );
				if ( is_array( $lock ) && ( $lock['token'] ?? '' ) === $token ) {
					self::delete_migration_lock_if_raw( $raw );
				}
			}
		} catch ( \Throwable $exception ) {
			// Best-effort release must never mask an upgrade failure already in flight.
		}
		self::release_migration_session_lock();
	}
	public static function on_activation(): void { self::ensure_capabilities(); self::maybe_upgrade(); }
	public static function maybe_upgrade(): void {
		$completed = (array) get_option( self::COMPLETED, array() );
		if ( in_array( '022_canonical_lesson_delivery_attendance_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_canonical_lesson_delivery_authority_schema(); }
		if ( in_array( '023_canonical_attendance_intake_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_canonical_attendance_intake_schema(); }
		if ( in_array( '024_post_intro_continuation_slot_reservation_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_canonical_continuation_schema(); }
		if ( in_array( '025_commercial_purchase_funding_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_commercial_purchase_schema(); }
		if ( in_array( '026_renewal_recurring_enrolment_authority', $completed, true ) ) { self::verify_renewal_recurring_enrolment_schema( ! in_array( '045_renewal_cycle_automatic_charge_at', $completed, true ) ); }
		if ( in_array( '027_google_calendar_meet_provider_integration', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_google_calendar_meet_provider_integration_schema(); }
		if ( in_array( '028_payment_execution_seam_provider_adapter', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_payment_execution_schema(); }
		if ( in_array( '029_payment_event_decision_claim_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_payment_event_decision_claim_schema(); }
		if ( in_array( '030_finance_payability_rate_statement_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_finance_payability_rate_statement_schema(); }
		if ( in_array( '031_portal_facing_services_principal_authorization', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_portal_facing_services_schema(); }
		if ( in_array( '032_notification_communications_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_notification_communications_schema(); }
		if ( in_array( '033_core_dataset_technical_prerequisites', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_core_dataset_technical_prerequisites_schema(); }
		if ( in_array( '034_teacher_onboarding_lifecycle', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_teacher_onboarding_lifecycle_schema(); }
		if ( in_array( '035_provider_reference_vault', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_provider_reference_vault_schema(); }
		if ( in_array( '036_checkout_session_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_checkout_session_authority_schema(); }
		if ( in_array( '037_student_account_claim_invitation_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_student_account_claim_invitation_schema(); }
		if ( in_array( '038_operational_cashbook_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_operational_cashbook_schema(); }
		if ( in_array( '039_payment_secret_cipher_version_width', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_payment_secret_cipher_version_width(); }
		if ( in_array( '040_notification_cipher_version_width', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_notification_cipher_version_width(); }
		if ( in_array( '041_teacher_principal_projection_repair', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_teacher_principal_projection(); }
		if ( in_array( '042_booking_teacher_delivery', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_booking_teacher_delivery_schema(); }
		if ( in_array( '055_recording_decision_authority', (array) get_option( self::COMPLETED, array() ), true ) ) { self::verify_recording_decision_authority_schema(); }
		if ( in_array( '069_booking_allocation', $completed, true ) ) { self::verify_booking_allocation_schema(); }
		if ( in_array( '070_stripe_live_mode', $completed, true ) ) { self::verify_stripe_live_mode_schema(); }
		if ( in_array( '074_god_mode_super_tester', $completed, true ) ) { self::verify_god_mode_super_tester_schema(); }
		if ( in_array( '087_finance_exception_dedupe', $completed, true ) ) { self::verify_finance_exception_dedupe_schema(); }
		if ( in_array( '088_golden_hour_window_definition_repair', $completed, true ) ) { self::verify_golden_hour_iran_global_schema(); }
		if ( in_array( '089_test_mode_settlement_marker', $completed, true ) ) { self::verify_test_mode_settlement_marker_schema(); }
		if ( in_array( '090_finance_cashbook_automation', $completed, true ) ) { self::verify_finance_cashbook_automation_schema(); }
		if ( in_array( '091_whatsapp_booking_groups', $completed, true ) ) { self::verify_whatsapp_booking_groups_schema(); }
		if ( in_array( '092_canonical_continuation_five_week_window', $completed, true ) ) { self::verify_canonical_continuation_five_week_window(); }
		if ( (string) get_option( self::OPTION ) === (string) DZN_PLATFORM_SCHEMA_VERSION && in_array( '043_booking_teacher_response', $completed, true ) && in_array( '044_booking_notification_recovery', $completed, true ) && in_array( '045_renewal_cycle_automatic_charge_at', $completed, true ) && in_array( '046_google_oauth_openid_subject', $completed, true ) && in_array( '047_stripe_canonical_account_reference', $completed, true ) && in_array( '048_post_intro_enrolment_automation', $completed, true ) && in_array( '049_finance_administration', $completed, true ) && in_array( '050_intro_payment_authority', $completed, true ) && in_array( '051_teacher_rate_origin', $completed, true ) && in_array( '052_payment_plan_choice', $completed, true ) && in_array( '054_lesson_reschedule_authority', $completed, true ) && in_array( '055_recording_decision_authority', $completed, true ) && in_array( '056_notification_management', $completed, true ) && in_array( '057_telnyx_provider_events', $completed, true ) && in_array( '058_golden_hour_pay_snapshot_details', $completed, true ) && in_array( '059_golden_hour_iran_global', $completed, true ) && in_array( '060_manual_refund_reservations', $completed, true ) && in_array( '061_statement_email_outbox', $completed, true ) && in_array( '062_statement_batch_runs', $completed, true ) && in_array( '063_finance_notification_outbox', $completed, true ) && in_array( '064_teacher_induction_progress', $completed, true ) && in_array( '065_confirmed_intro_cancellation', $completed, true ) && in_array( '066_consent_lifecycle_authority', $completed, true ) && in_array( '067_recording_archive_authority', $completed, true ) && in_array( '068_google_meet_classroom_authority', $completed, true ) && in_array( '069_booking_allocation', $completed, true ) && in_array( '070_stripe_live_mode', $completed, true ) && in_array( '071_post_intro_feedback', $completed, true ) && in_array( '072_intro_recurring_slot_override', $completed, true ) && in_array( '073_teacher_lesson_notes', $completed, true ) && in_array( '074_god_mode_super_tester', $completed, true ) && in_array( '075_teacher_booking_declines', $completed, true ) && in_array( '076_instrument_aware_availability', $completed, true ) && in_array( '077_notification_manual_send', $completed, true ) && in_array( '078_people_directory_contacts', $completed, true ) && in_array( '079_telnyx_template_text', $completed, true ) && in_array( '080_intro_payment_expiry', $completed, true ) && in_array( '081_teacher_booking_priorities', $completed, true ) && in_array( '082_booking_reoffer_lift', $completed, true ) && in_array( '083_telnyx_receipt_evidence', $completed, true ) && in_array( '084_telnyx_correlation_scope', $completed, true ) && in_array( '085_teacher_statement_disbursements', $completed, true ) && in_array( '086_intro_payment_reconciliation', $completed, true ) && in_array( '087_finance_exception_dedupe', $completed, true ) && in_array( '088_golden_hour_window_definition_repair', $completed, true ) && in_array( '089_test_mode_settlement_marker', $completed, true ) && in_array( '090_finance_cashbook_automation', $completed, true ) && in_array( '091_whatsapp_booking_groups', $completed, true ) && in_array( '092_canonical_continuation_five_week_window', $completed, true ) && in_array( '093_teacher_principal_role_backfill', $completed, true ) && in_array( '094_direct_term_renewal_authority', $completed, true ) && in_array( '095_direct_enrolment_authority', $completed, true ) && in_array( '096_direct_term_activation', $completed, true ) && in_array( '097_meet_conference_occurrence_binding', $completed, true ) && in_array( '098_post_intro_slot_conflict', $completed, true ) && in_array( '099_booking_waiting_list', $completed, true ) && in_array( '099_post_intro_recovery_diagnostics', $completed, true ) && in_array( '100_portal_notification_buttons', $completed, true ) && in_array( '101_configuration_centre', $completed, true ) && in_array( '102_meet_recording_retention', $completed, true ) && in_array( '103_notification_rule_engine', $completed, true ) && in_array( '104_canonical_attendance_correction_authority', $completed, true ) && in_array( '105_remuneration_agreements', $completed, true ) && in_array( '106_statement_lifecycle_authority', $completed, true ) && ! self::booking_reoffer_lift_needs_repair() ) { self::verify_current_schema(); self::ensure_capabilities(); return; }
		self::ensure_capabilities();
		$token = wp_generate_uuid4();
		self::acquire_migration_lock( $token );
		try { self::refresh_migration_lock( $token ); } catch ( \Throwable $exception ) { self::release_migration_lock( $token ); throw $exception; }
		// Schema-40 installs may hold a canonical link with a stale compatibility
		// projection. Fresh installs have no principal data to repair.
		try {
			$completed = (array) get_option( self::COMPLETED, array() );
			if ( (string) get_option( self::OPTION ) === '40' && ! in_array( '041_teacher_principal_projection_repair', $completed, true ) ) {
				self::install_teacher_principal_projection_repair();
				$completed[] = '041_teacher_principal_projection_repair';
				self::record_completed_migration( $token, $completed );
			}
		} catch ( \Throwable $exception ) {
			self::release_migration_lock( $token );
			throw $exception;
		}
		try { foreach(array('001_initial_core_schema'=>array(__CLASS__,'install'),'002_principal_invitation_foundation'=>array(__CLASS__,'install_principal_invitation_foundation'),'003_invitation_recipient_snapshot'=>array(__CLASS__,'install_invitation_recipient_snapshot'),'004_teaching_eligibility_foundation'=>array(__CLASS__,'install_teaching_eligibility_foundation'),'005_teacher_availability_foundation'=>array(__CLASS__,'install_teacher_availability_foundation'),'006_booking_request_core'=>array(__CLASS__,'install_booking_request_core'),'007_booking_request_intake_privacy'=>array(__CLASS__,'install_booking_request_intake_privacy'),'008_coordination_candidate_foundation'=>array(__CLASS__,'install_coordination_candidate_foundation'),'009_teacher_availability_assent'=>array(__CLASS__,'install_teacher_availability_assent'),'010_proposal_foundation'=>array(__CLASS__,'install_proposal_foundation'),'011_provisional_acceptance_evidence'=>array(__CLASS__,'install_provisional_acceptance_evidence'),'012_student_identity_acceptance_authority'=>array(__CLASS__,'install_student_identity_acceptance_authority'),'013_final_acceptance_arrangement_foundation'=>array(__CLASS__,'install_final_acceptance_arrangement_foundation'),'014_canonical_enrolment_foundation'=>array(__CLASS__,'install_canonical_enrolment_foundation'),'015_enrolment_conversion_authority'=>array(__CLASS__,'install_enrolment_conversion_authority'),'016_teacher_assignment_foundation'=>array(__CLASS__,'install_teacher_assignment_foundation'),'017_canonical_term_foundation'=>array(__CLASS__,'install_canonical_term_foundation'),'018_canonical_term_authority'=>array(__CLASS__,'install_canonical_term_authority'),'019_canonical_enrolment_lifecycle_authority'=>array(__CLASS__,'install_canonical_enrolment_lifecycle_authority'),'020_canonical_lesson_authority'=>array(__CLASS__,'install_canonical_lesson_authority'),'021_canonical_lesson_schedule_authority'=>array(__CLASS__,'install_canonical_lesson_schedule_authority'),'022_canonical_lesson_delivery_attendance_authority'=>array(__CLASS__,'install_canonical_lesson_delivery_attendance_authority'),'023_canonical_attendance_intake_authority'=>array(__CLASS__,'install_canonical_attendance_intake_authority'),'024_post_intro_continuation_slot_reservation_authority'=>array(__CLASS__,'install_canonical_continuation_authority'),'025_commercial_purchase_funding_authority'=>array(__CLASS__,'install_commercial_purchase_authority'),'026_renewal_recurring_enrolment_authority'=>array(__CLASS__,'install_renewal_recurring_enrolment_authority'),'027_google_calendar_meet_provider_integration'=>array(__CLASS__,'install_google_calendar_meet_provider_integration'),'028_payment_execution_seam_provider_adapter'=>array(__CLASS__,'install_payment_execution_seam'),'029_payment_event_decision_claim_authority'=>array(__CLASS__,'install_payment_event_decision_claim_authority'),'030_finance_payability_rate_statement_authority'=>array(__CLASS__,'install_finance_payability_rate_statement_authority'),'031_portal_facing_services_principal_authorization'=>array(__CLASS__,'install_portal_facing_services_principal_authorization'),'032_notification_communications_authority'=>array(__CLASS__,'install_notification_communications_authority'),'033_core_dataset_technical_prerequisites'=>array(__CLASS__,'install_core_dataset_technical_prerequisites'),'034_teacher_onboarding_lifecycle'=>array(__CLASS__,'install_teacher_onboarding_lifecycle'),'035_provider_reference_vault'=>array(__CLASS__,'install_provider_reference_vault'),'036_checkout_session_authority'=>array(__CLASS__,'install_checkout_session_authority'),'037_student_account_claim_invitation_authority'=>array(__CLASS__,'install_student_account_claim_invitation_authority'),'038_operational_cashbook_authority'=>array(__CLASS__,'install_operational_cashbook_authority'),'039_payment_secret_cipher_version_width'=>array(__CLASS__,'install_payment_secret_cipher_version_width'),'040_notification_cipher_version_width'=>array(__CLASS__,'install_notification_cipher_version_width'),'042_booking_teacher_delivery'=>array(__CLASS__,'install_booking_teacher_delivery')) as $id=>$migration){$done=(array)get_option(self::COMPLETED,array());if(in_array($id,$done,true))continue;self::refresh_migration_lock($token);call_user_func($migration);self::verify_schema();if($id==='002_principal_invitation_foundation'||$id==='003_invitation_recipient_snapshot'){self::verify_principal_invitation_schema();self::verify_delivery_preparation_schema();}if($id==='004_teaching_eligibility_foundation')self::verify_teaching_eligibility_schema();if($id==='005_teacher_availability_foundation')self::verify_teacher_availability_schema();if($id==='006_booking_request_core')self::verify_booking_request_schema();if($id==='007_booking_request_intake_privacy')self::verify_booking_request_intake_privacy_schema();if($id==='008_coordination_candidate_foundation')self::verify_coordination_candidate_schema();if($id==='009_teacher_availability_assent')self::verify_teacher_availability_assent_schema();if($id==='010_proposal_foundation')self::verify_proposal_schema();if($id==='011_provisional_acceptance_evidence')self::verify_provisional_acceptance_schema();if($id==='012_student_identity_acceptance_authority')self::verify_student_identity_acceptance_authority_schema();if($id==='013_final_acceptance_arrangement_foundation')self::verify_final_acceptance_arrangement_schema();if($id==='014_canonical_enrolment_foundation')self::verify_canonical_enrolment_schema();if($id==='015_enrolment_conversion_authority')self::verify_enrolment_conversion_schema();if($id==='016_teacher_assignment_foundation')self::verify_teacher_assignment_schema();if($id==='017_canonical_term_foundation')self::verify_canonical_term_schema();if($id==='018_canonical_term_authority')self::verify_canonical_term_authority_schema();if($id==='019_canonical_enrolment_lifecycle_authority')self::verify_canonical_enrolment_lifecycle_authority_schema();if($id==='020_canonical_lesson_authority')self::verify_canonical_lesson_authority_schema();if($id==='021_canonical_lesson_schedule_authority')self::verify_canonical_lesson_schedule_authority_schema();if($id==='022_canonical_lesson_delivery_attendance_authority')self::verify_canonical_lesson_delivery_authority_schema();if($id==='023_canonical_attendance_intake_authority')self::verify_canonical_attendance_intake_schema();if($id==='024_post_intro_continuation_slot_reservation_authority')self::verify_canonical_continuation_schema();if($id==='025_commercial_purchase_funding_authority')self::verify_commercial_purchase_schema();if($id==='026_renewal_recurring_enrolment_authority')self::verify_renewal_recurring_enrolment_schema();if($id==='027_google_calendar_meet_provider_integration')self::verify_google_calendar_meet_provider_integration_schema();if($id==='028_payment_execution_seam_provider_adapter')self::verify_payment_execution_schema();if($id==='029_payment_event_decision_claim_authority')self::verify_payment_event_decision_claim_schema();if($id==='030_finance_payability_rate_statement_authority')self::verify_finance_payability_rate_statement_schema();if($id==='031_portal_facing_services_principal_authorization')self::verify_portal_facing_services_schema();if($id==='032_notification_communications_authority')self::verify_notification_communications_schema();if($id==='033_core_dataset_technical_prerequisites')self::verify_core_dataset_technical_prerequisites_schema();if($id==='034_teacher_onboarding_lifecycle')self::verify_teacher_onboarding_lifecycle_schema();if($id==='035_provider_reference_vault')self::verify_provider_reference_vault_schema();if($id==='036_checkout_session_authority')self::verify_checkout_session_authority_schema();if($id==='037_student_account_claim_invitation_authority')self::verify_student_account_claim_invitation_schema();if($id==='038_operational_cashbook_authority')self::verify_operational_cashbook_schema();if($id==='039_payment_secret_cipher_version_width')self::verify_payment_secret_cipher_version_width();if($id==='040_notification_cipher_version_width')self::verify_notification_cipher_version_width();if($id==='042_booking_teacher_delivery')self::verify_booking_teacher_delivery_schema();$done[]=$id;self::record_completed_migration($token,$done);} self::refresh_migration_lock($token); self::verify_canonical_lesson_schedule_authority_schema();self::verify_portal_facing_services_schema();self::verify_teacher_onboarding_lifecycle_schema();self::verify_booking_teacher_delivery_schema(); }
		catch ( \Throwable $exception ) {
			self::release_migration_lock( $token );
			throw $exception;
		}
		try {
			$done=(array)get_option(self::COMPLETED,array());
			self::refresh_migration_lock($token);
			if(!in_array('043_booking_teacher_response',$done,true)){self::refresh_migration_lock($token);
				self::install_booking_teacher_response();self::verify_schema();self::verify_booking_teacher_response_schema();
				$done[]='043_booking_teacher_response';self::record_completed_migration($token,$done);
			}
			if(!in_array('044_booking_notification_recovery',$done,true)){self::refresh_migration_lock($token);
				self::install_booking_notification_recovery();self::verify_booking_teacher_response_schema();self::verify_google_oauth_scope_policy();
				$done[]='044_booking_notification_recovery';self::record_completed_migration($token,$done);
			}
			if(!in_array('045_renewal_cycle_automatic_charge_at',$done,true)){self::refresh_migration_lock($token);
				self::install_renewal_cycle_automatic_charge_at();self::verify_renewal_recurring_enrolment_schema();
				$done[]='045_renewal_cycle_automatic_charge_at';self::record_completed_migration($token,$done);
			}
			if(!in_array('046_google_oauth_openid_subject',$done,true)){self::refresh_migration_lock($token);
				self::install_google_oauth_openid_subject();self::verify_google_oauth_scope_policy();
				$done[]='046_google_oauth_openid_subject';self::record_completed_migration($token,$done);
			}
			if(!in_array('047_stripe_canonical_account_reference',$done,true)){self::refresh_migration_lock($token);
				self::install_stripe_canonical_account_reference();self::verify_stripe_canonical_account_reference();
				$done[]='047_stripe_canonical_account_reference';self::record_completed_migration($token,$done);
			}
			if(!in_array('048_post_intro_enrolment_automation',$done,true)){self::refresh_migration_lock($token);
				self::install_post_intro_enrolment_automation();self::verify_post_intro_enrolment_automation_schema();
				$done[]='048_post_intro_enrolment_automation';self::record_completed_migration($token,$done);
			}
			if(!in_array('049_finance_administration',$done,true)){self::refresh_migration_lock($token);
				self::install_finance_administration();self::verify_finance_administration_schema();
				$done[]='049_finance_administration';self::record_completed_migration($token,$done);
			}
			if(!in_array('050_intro_payment_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_intro_payment_authority();self::verify_intro_payment_authority_schema();
				$done[]='050_intro_payment_authority';self::record_completed_migration($token,$done);
			}
			if(!in_array('051_teacher_rate_origin',$done,true)){self::refresh_migration_lock($token);
				self::install_teacher_rate_origin();self::verify_teacher_rate_origin_schema();self::verify_finance_payability_rate_statement_schema();
				$done[]='051_teacher_rate_origin';self::record_completed_migration($token,$done);
			}
			if(!in_array('052_payment_plan_choice',$done,true)){self::refresh_migration_lock($token);
				self::install_payment_plan_choice();self::verify_payment_plan_choice_schema();
				$done[]='052_payment_plan_choice';self::record_completed_migration($token,$done);
			}
			if(!in_array('054_lesson_reschedule_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_lesson_reschedule_authority();self::verify_lesson_reschedule_authority_schema();
				$done[]='054_lesson_reschedule_authority';self::record_completed_migration($token,$done);
			}
			if(!in_array('055_recording_decision_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_recording_decision_authority();self::verify_recording_decision_authority_schema();
				$done[]='055_recording_decision_authority';self::record_completed_migration($token,$done);
			}
			if(!in_array('056_notification_management',$done,true)){self::refresh_migration_lock($token);
				self::install_notification_management();self::verify_notification_management_schema();
				$done[]='056_notification_management';self::record_completed_migration($token,$done);
			}
			if(!in_array('057_telnyx_provider_events',$done,true)){self::refresh_migration_lock($token);
				self::install_telnyx_provider_events();self::verify_telnyx_provider_events_schema();
				$done[]='057_telnyx_provider_events';self::record_completed_migration($token,$done);
			}
			if(!in_array('058_golden_hour_pay_snapshot_details',$done,true)){self::refresh_migration_lock($token);
				self::install_golden_hour_pay_snapshot_details();self::verify_golden_hour_pay_snapshot_details_schema();
				$done[]='058_golden_hour_pay_snapshot_details';self::record_completed_migration($token,$done);
			}
			if(!in_array('059_golden_hour_iran_global',$done,true)){self::refresh_migration_lock($token);
				self::install_golden_hour_iran_global();self::verify_golden_hour_iran_global_schema();
				$done[]='059_golden_hour_iran_global';self::record_completed_migration($token,$done);
			}
			if(!in_array('060_manual_refund_reservations',$done,true)){self::refresh_migration_lock($token);
				self::install_manual_refund_reservations();self::verify_manual_refund_reservations_schema();
				$done[]='060_manual_refund_reservations';self::record_completed_migration($token,$done);
			}
			if(!in_array('061_statement_email_outbox',$done,true)){self::refresh_migration_lock($token);
				self::install_statement_email_outbox();self::verify_statement_email_outbox_schema();
				$done[]='061_statement_email_outbox';self::record_completed_migration($token,$done);
			}
			if(!in_array('062_statement_batch_runs',$done,true)){self::refresh_migration_lock($token);
				self::install_statement_batch_runs();self::verify_statement_batch_runs_schema();
				$done[]='062_statement_batch_runs';self::record_completed_migration($token,$done);
			}
			if(!in_array('063_finance_notification_outbox',$done,true)){self::refresh_migration_lock($token);
				self::install_finance_notification_outbox();self::verify_finance_notification_outbox_schema();
				$done[]='063_finance_notification_outbox';self::record_completed_migration($token,$done);
			}
			if(!in_array('064_teacher_induction_progress',$done,true)){self::refresh_migration_lock($token);
				self::install_teacher_induction_progress();self::verify_teacher_induction_progress_schema();
				$done[]='064_teacher_induction_progress';self::record_completed_migration($token,$done);
			}

			if(!in_array('065_confirmed_intro_cancellation',$done,true)){self::refresh_migration_lock($token);
				self::install_confirmed_intro_cancellation();self::verify_confirmed_intro_cancellation_schema();
				$done[]='065_confirmed_intro_cancellation';self::record_completed_migration($token,$done);
			}
			if(!in_array('066_consent_lifecycle_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_consent_lifecycle_authority();self::verify_consent_lifecycle_authority_schema();
				$done[]='066_consent_lifecycle_authority';self::record_completed_migration($token,$done);
			}
			if(!in_array('067_recording_archive_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_recording_archive_authority();self::verify_recording_archive_authority_schema();
				$done[]='067_recording_archive_authority';self::record_completed_migration($token,$done);
			}
			if(!in_array('068_google_meet_classroom_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_google_meet_classroom_authority();self::verify_google_meet_classroom_authority_schema();
				$done[]='068_google_meet_classroom_authority';self::record_completed_migration($token,$done);
			}
			if(!in_array('069_booking_allocation',$done,true)){self::refresh_migration_lock($token);
				self::install_booking_allocation();self::verify_booking_allocation_schema();
				$done[]='069_booking_allocation';self::record_completed_migration($token,$done);
			}
			if(!in_array('070_stripe_live_mode',$done,true)){self::refresh_migration_lock($token);
				self::install_stripe_live_mode();self::verify_stripe_live_mode_schema();
				$done[]='070_stripe_live_mode';self::record_completed_migration($token,$done);
			}
			if(!in_array('071_post_intro_feedback',$done,true)){self::refresh_migration_lock($token);
				self::install_post_intro_feedback();self::verify_post_intro_feedback_schema();
				$done[]='071_post_intro_feedback';self::record_completed_migration($token,$done);
			}
			if(!in_array('072_intro_recurring_slot_override',$done,true)){self::refresh_migration_lock($token);
				self::install_intro_recurring_slot_override();self::verify_intro_recurring_slot_override_schema();
				$done[]='072_intro_recurring_slot_override';self::record_completed_migration($token,$done);
			}
			if(!in_array('073_teacher_lesson_notes',$done,true)){self::refresh_migration_lock($token);
				self::install_teacher_lesson_notes();self::verify_teacher_lesson_notes_schema();
				$done[]='073_teacher_lesson_notes';self::record_completed_migration($token,$done);
			}
			if(!in_array('074_god_mode_super_tester',$done,true)){self::refresh_migration_lock($token);
				self::install_god_mode_super_tester();self::verify_god_mode_super_tester_schema();
				$done[]='074_god_mode_super_tester';self::record_completed_migration($token,$done);
			}
			if(!in_array('075_teacher_booking_declines',$done,true)){self::refresh_migration_lock($token);
				self::install_teacher_booking_declines();self::verify_teacher_booking_declines_schema();
				$done[]='075_teacher_booking_declines';self::record_completed_migration($token,$done);
			}
			if(!in_array('076_instrument_aware_availability',$done,true)){self::refresh_migration_lock($token);
				self::install_instrument_aware_availability();self::verify_instrument_aware_availability();
				$done[]='076_instrument_aware_availability';self::record_completed_migration($token,$done);
			}
			if(!in_array('077_notification_manual_send',$done,true)){self::refresh_migration_lock($token);
				self::install_notification_manual_send();self::verify_notification_manual_send_schema();
				$done[]='077_notification_manual_send';self::record_completed_migration($token,$done);
			}
			if(!in_array('078_people_directory_contacts',$done,true)){self::refresh_migration_lock($token);
				self::install_people_directory_contacts();self::verify_people_directory_contacts_schema();
				$done[]='078_people_directory_contacts';self::record_completed_migration($token,$done);
			}
			if(!in_array('079_telnyx_template_text',$done,true)){self::refresh_migration_lock($token);
				self::install_telnyx_template_text();self::verify_telnyx_template_text_schema();
				$done[]='079_telnyx_template_text';self::record_completed_migration($token,$done);
			}
			if(!in_array('080_intro_payment_expiry',$done,true)){self::refresh_migration_lock($token);
				self::install_intro_payment_expiry();self::verify_intro_payment_expiry_schema();
				$done[]='080_intro_payment_expiry';self::record_completed_migration($token,$done);
			}
			if(!in_array('081_teacher_booking_priorities',$done,true)){self::refresh_migration_lock($token);
				self::install_teacher_booking_priorities();self::verify_teacher_booking_priorities_schema();
				$done[]='081_teacher_booking_priorities';self::record_completed_migration($token,$done);
			}
			if(!in_array('082_booking_reoffer_lift',$done,true)||self::booking_reoffer_lift_needs_repair()){
				self::install_booking_reoffer_lift();self::verify_booking_reoffer_lift_schema();
				if(!in_array('082_booking_reoffer_lift',$done,true)){self::refresh_migration_lock($token);$done[]='082_booking_reoffer_lift';self::record_completed_migration($token,$done);}
			}
			if(!in_array('083_telnyx_receipt_evidence',$done,true)){self::refresh_migration_lock($token);
				self::install_telnyx_receipt_evidence();self::verify_telnyx_receipt_evidence_schema();
				$done[]='083_telnyx_receipt_evidence';self::record_completed_migration($token,$done);
			}
			if(!in_array('084_telnyx_correlation_scope',$done,true)){self::refresh_migration_lock($token);
				self::install_telnyx_correlation_scope();self::verify_telnyx_correlation_scope_schema();
				$done[]='084_telnyx_correlation_scope';self::record_completed_migration($token,$done);
			}
			if(!in_array('085_teacher_statement_disbursements',$done,true)){self::refresh_migration_lock($token);
				self::install_teacher_statement_disbursements();self::verify_teacher_statement_disbursements_schema();
				$done[]='085_teacher_statement_disbursements';self::record_completed_migration($token,$done);
			}
			if(!in_array('086_intro_payment_reconciliation',$done,true)){self::refresh_migration_lock($token);
				self::install_intro_payment_reconciliation();self::verify_intro_payment_reconciliation_schema();
				$done[]='086_intro_payment_reconciliation';self::record_completed_migration($token,$done);
			}
			if(!in_array('087_finance_exception_dedupe',$done,true)){self::refresh_migration_lock($token);
				self::install_finance_exception_dedupe();self::verify_finance_exception_dedupe_schema();
				$done[]='087_finance_exception_dedupe';self::record_completed_migration($token,$done);
			}
			if(!in_array('088_golden_hour_window_definition_repair',$done,true)){self::refresh_migration_lock($token);
				self::install_golden_hour_window_definition_repair();self::verify_golden_hour_iran_global_schema();
				$done[]='088_golden_hour_window_definition_repair';self::record_completed_migration($token,$done);
			}
			if(!in_array('089_test_mode_settlement_marker',$done,true)){self::refresh_migration_lock($token);
				self::install_test_mode_settlement_marker();self::verify_test_mode_settlement_marker_schema();
				$done[]='089_test_mode_settlement_marker';self::record_completed_migration($token,$done);
			}
			if(!in_array('090_finance_cashbook_automation',$done,true)){self::refresh_migration_lock($token);
				self::install_finance_cashbook_automation();self::verify_finance_cashbook_automation_schema();
				$done[]='090_finance_cashbook_automation';self::record_completed_migration($token,$done);
			}
			if(!in_array('091_whatsapp_booking_groups',$done,true)){self::refresh_migration_lock($token);
				self::install_whatsapp_booking_groups();self::verify_whatsapp_booking_groups_schema();
				$done[]='091_whatsapp_booking_groups';self::record_completed_migration($token,$done);
			}
			if(!in_array('092_canonical_continuation_five_week_window',$done,true)){self::refresh_migration_lock($token);
				self::install_canonical_continuation_five_week_window();self::verify_canonical_continuation_five_week_window();
				$done[]='092_canonical_continuation_five_week_window';self::record_completed_migration($token,$done);
			}
			if(!in_array('093_teacher_principal_role_backfill',$done,true)){self::refresh_migration_lock($token);
				self::install_teacher_principal_role_backfill();
				$done[]='093_teacher_principal_role_backfill';self::record_completed_migration($token,$done);
			}
			if(!in_array('094_direct_term_renewal_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_direct_term_renewal_authority();
				$done[]='094_direct_term_renewal_authority';self::record_completed_migration($token,$done);
			}
			if(!in_array('095_direct_enrolment_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_direct_enrolment_authority();
				$done[]='095_direct_enrolment_authority';self::record_completed_migration($token,$done);
			}
			if(!in_array('096_direct_term_activation',$done,true)){self::refresh_migration_lock($token);
				self::install_direct_term_activation();
				$done[]='096_direct_term_activation';self::record_completed_migration($token,$done);
			}
			if(!in_array('097_meet_conference_occurrence_binding',$done,true)){self::refresh_migration_lock($token);
				self::install_meet_conference_occurrence_binding();self::verify_meet_conference_occurrence_binding();
				$done[]='097_meet_conference_occurrence_binding';self::record_completed_migration($token,$done);
			}
			if(!in_array('098_post_intro_slot_conflict',$done,true)){self::refresh_migration_lock($token);
				self::install_post_intro_slot_conflict();self::verify_post_intro_slot_conflict();
				$done[]='098_post_intro_slot_conflict';self::record_completed_migration($token,$done);
			}
			if(!in_array('099_booking_waiting_list',$done,true)){self::refresh_migration_lock($token);
				self::install_booking_waiting_list();
				$done[]='099_booking_waiting_list';self::record_completed_migration($token,$done);
			}
			if(!in_array('099_post_intro_recovery_diagnostics',$done,true)){self::refresh_migration_lock($token);
				self::install_post_intro_recovery_diagnostics();self::verify_post_intro_recovery_diagnostics();
				$done[]='099_post_intro_recovery_diagnostics';self::record_completed_migration($token,$done);
			}
			if(!in_array('100_portal_notification_buttons',$done,true)){self::refresh_migration_lock($token);
				global $wpdb;
				$table=$wpdb->prefix.'dzn_portal_notifications';
				if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'button_parts'")){
					$wpdb->query("ALTER TABLE {$table} ADD COLUMN button_parts MEDIUMTEXT NULL");
				}
				self::verify_portal_notification_buttons();
				$done[]='100_portal_notification_buttons';self::record_completed_migration($token,$done);
			}
			if(!in_array('101_configuration_centre',$done,true)){self::refresh_migration_lock($token);
				self::install_configuration_centre();self::verify_configuration_centre_schema();
				$done[]='101_configuration_centre';self::record_completed_migration($token,$done);
			}
			if(!in_array('102_meet_recording_retention',$done,true)){self::refresh_migration_lock($token);
				self::install_meet_recording_retention();self::verify_meet_recording_retention_schema();
				$done[]='102_meet_recording_retention';self::record_completed_migration($token,$done);
			}
			if(!in_array('103_notification_rule_engine',$done,true)){self::refresh_migration_lock($token);
				self::install_notification_rule_engine();self::verify_notification_rule_engine();
				$done[]='103_notification_rule_engine';self::record_completed_migration($token,$done);
			}
			if(!in_array('104_canonical_attendance_correction_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_canonical_attendance_correction_authority();self::verify_canonical_attendance_correction_authority_schema();
				$done[]='104_canonical_attendance_correction_authority';self::record_completed_migration($token,$done);
			}
			if(!in_array('105_remuneration_agreements',$done,true)){self::refresh_migration_lock($token);
				self::install_remuneration_agreements();self::verify_remuneration_agreements_schema();
				$done[]='105_remuneration_agreements';self::record_completed_migration($token,$done);
			}
			if(!in_array('106_statement_lifecycle_authority',$done,true)){self::refresh_migration_lock($token);
				self::install_statement_lifecycle_authority();self::verify_statement_lifecycle_authority_schema();
				$done[]='106_statement_lifecycle_authority';self::record_completed_migration($token,$done);
			}
			self::refresh_migration_lock($token);self::verify_teacher_rate_origin_schema();self::verify_intro_payment_authority_schema();self::verify_finance_administration_schema();self::verify_post_intro_enrolment_automation_schema();self::verify_payment_plan_choice_schema();self::verify_stripe_canonical_account_reference();self::verify_booking_teacher_response_schema();self::verify_google_oauth_scope_policy();self::verify_renewal_recurring_enrolment_schema();self::verify_lesson_reschedule_authority_schema();self::verify_recording_decision_authority_schema();self::verify_notification_management_schema();self::verify_telnyx_provider_events_schema();self::verify_telnyx_template_text_schema();self::verify_golden_hour_pay_snapshot_details_schema();self::verify_golden_hour_iran_global_schema();self::verify_test_mode_settlement_marker_schema();self::verify_manual_refund_reservations_schema();self::verify_statement_email_outbox_schema();self::verify_statement_batch_runs_schema();self::verify_finance_notification_outbox_schema();self::verify_teacher_induction_progress_schema();self::verify_confirmed_intro_cancellation_schema();self::verify_recording_archive_authority_schema();self::verify_google_meet_classroom_authority_schema();self::verify_booking_allocation_schema();self::verify_stripe_live_mode_schema();self::verify_post_intro_feedback_schema();self::verify_intro_recurring_slot_override_schema();self::verify_teacher_lesson_notes_schema();self::verify_god_mode_super_tester_schema();self::verify_teacher_booking_declines_schema();self::verify_notification_manual_send_schema();self::verify_people_directory_contacts_schema();self::verify_booking_reoffer_lift_schema();self::verify_telnyx_receipt_evidence_schema();self::verify_telnyx_correlation_scope_schema();self::verify_teacher_statement_disbursements_schema();self::verify_intro_payment_reconciliation_schema();self::verify_finance_exception_dedupe_schema();self::verify_finance_cashbook_automation_schema();self::verify_whatsapp_booking_groups_schema();self::verify_direct_term_renewal_authority_schema();self::verify_direct_enrolment_authority_schema();self::verify_direct_term_activation_schema();self::verify_meet_conference_occurrence_binding();self::verify_post_intro_slot_conflict();self::verify_booking_waiting_list_schema();self::verify_post_intro_recovery_diagnostics();self::verify_configuration_centre_schema();self::verify_meet_recording_retention_schema();self::verify_teacher_principal_role_backfill();self::verify_notification_rule_engine();self::verify_canonical_attendance_correction_authority_schema(); self::verify_remuneration_agreements_schema(); self::verify_statement_lifecycle_authority_schema(); self::assert_migration_lock_owned($token); update_option( self::OPTION, DZN_PLATFORM_SCHEMA_VERSION, false );
		} finally { self::release_migration_lock( $token ); }
	}
	/**
	 * Confirmed introductory booking cancellation (Schema 058 / migration 065).
	 *
	 * Additive only: immutable cancellation evidence, command idempotency and a durable
	 * provider-retraction outbox. No provider identifier, join URL or contact value is stored.
	 */
	private static function install_confirmed_intro_cancellation():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}booking_request_cancellations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,confirmation_id bigint unsigned NOT NULL,booking_request_id bigint unsigned NOT NULL,delivery_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,reason_code varchar(64) NOT NULL,evidence_reference_digest char(64) NOT NULL,previous_confirmation_state varchar(24) NOT NULL,previous_delivery_state varchar(24) NOT NULL,previous_request_lifecycle varchar(24) NOT NULL,previous_request_resolution varchar(32) NOT NULL,cancelled_at datetime NOT NULL,cancelled_by bigint unsigned NOT NULL,command_key_digest char(64) NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY confirmation_id(confirmation_id),UNIQUE KEY command_key_digest(command_key_digest),KEY request_id(booking_request_id),KEY student_id(student_id),KEY cancelled_at(cancelled_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}booking_request_cancellation_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,cancellation_id bigint unsigned NOT NULL,result_state varchar(24) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY cancellation_id(cancellation_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}booking_request_provider_retraction_jobs (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,cancellation_id bigint unsigned NOT NULL,confirmation_id bigint unsigned NOT NULL,connection_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,state varchar(16) NOT NULL,idempotency_key char(64) NOT NULL,attempt_count int unsigned NOT NULL DEFAULT 0,next_attempt_at datetime NULL,lease_token_digest char(64) NULL,lease_expires_at datetime NULL,last_error_code varchar(64) NULL,completed_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY cancellation_id(cancellation_id),UNIQUE KEY idempotency_key(idempotency_key),KEY dispatch(state,next_attempt_at),KEY confirmation_id(confirmation_id)) ENGINE=InnoDB $c"
		);
		foreach($tables as $sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: confirmed intro cancellation');}
	}
	private static function verify_confirmed_intro_cancellation_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$tables=array(
			'booking_request_cancellations'=>array('uid','confirmation_id','booking_request_id','delivery_id','teacher_id','student_id','reason_code','evidence_reference_digest','previous_confirmation_state','previous_delivery_state','previous_request_lifecycle','previous_request_resolution','cancelled_at','cancelled_by','command_key_digest','created_at'),
			'booking_request_cancellation_commands'=>array('uid','command_key_digest','command_payload_digest','cancellation_id','result_state','created_at','created_by'),
			'booking_request_provider_retraction_jobs'=>array('uid','cancellation_id','confirmation_id','connection_id','teacher_id','state','idempotency_key','attempt_count','next_attempt_at','lease_token_digest','lease_expires_at','last_error_code','completed_at','created_at','updated_at')
		);
		foreach($tables as $table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: '.$table.' must use InnoDB');foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}
		foreach(array(array('booking_request_cancellations','confirmation_id',true,array('confirmation_id')),array('booking_request_cancellations','command_key_digest',true,array('command_key_digest')),array('booking_request_cancellation_commands','command_key_digest',true,array('command_key_digest')),array('booking_request_provider_retraction_jobs','cancellation_id',true,array('cancellation_id')),array('booking_request_provider_retraction_jobs','idempotency_key',true,array('idempotency_key')),array('booking_request_provider_retraction_jobs','dispatch',false,array('state','next_attempt_at')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: cancellation index '.$index[0].'.'.$index[1]);
	}

	/**
	 * Notification management (Schema 056): the persistent website inbox and its read state.
	 *
	 * Additive only. It creates one table, performs no backfill, writes no notification, stores no contact
	 * value, no one-time secret and no provider identifier, and leaves the canonical delivery aggregate
	 * untouched. A message is addressed to one WordPress user and deduplicated by a keyed event digest.
	 */
	private static function install_notification_management():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$sql="CREATE TABLE {$p}portal_notifications (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,event_key varchar(64) NOT NULL,category varchar(24) NOT NULL,audience varchar(16) NOT NULL,recipient_id bigint unsigned NOT NULL,wp_user_id bigint unsigned NOT NULL,title varchar(191) NOT NULL,body text NOT NULL,link_url varchar(255) NULL,source_kind varchar(32) NOT NULL,source_id bigint unsigned NOT NULL,dedupe_key char(64) NOT NULL,read_at datetime NULL,created_at datetime NOT NULL,expires_at datetime NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY dedupe_key(dedupe_key),KEY user_unread(wp_user_id,read_at,created_at),KEY recipient(audience,recipient_id,created_at),KEY created_at(created_at)) ENGINE=InnoDB $c";
		dbDelta($sql);
		if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: portal_notifications');
	}
	/** Fail closed unless the website inbox is exactly the additive, contact-free store it declares. */
	private static function verify_notification_management_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $table=$p.'portal_notifications';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing portal_notifications');
		if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: portal_notifications must use InnoDB');
		foreach(array('uid','event_key','category','audience','recipient_id','wp_user_id','title','body','link_url','source_kind','source_id','dedupe_key','read_at','created_at','expires_at') as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing portal_notifications.'.$column);
		foreach(array('email','phone','whatsapp','secret','token','payload','provider','envelope','contact') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '%{$forbidden}%'"))throw new \RuntimeException('Migration verification failed: website inbox must stay contact-free and provider-neutral: '.$forbidden);
		if(!self::has_index($table,'dedupe_key',true))throw new \RuntimeException('Migration verification failed: portal notification dedupe key');
		if(!self::has_index($table,'user_unread',false))throw new \RuntimeException('Migration verification failed: portal notification unread index');
		$dedupe=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'dedupe_key'");
		if(!$dedupe||strtolower((string)$dedupe->Type)!=='char(64)'||$dedupe->Null!=='NO')throw new \RuntimeException('Migration verification failed: portal notification dedupe structure');
		$foreign=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND CONSTRAINT_TYPE IN ('FOREIGN KEY','CHECK')",$table));
		if($foreign>0)throw new \RuntimeException('Migration verification failed: portal notifications must not use foreign keys or CHECK constraints');
	}

	/** Additive, staff-owned feedback attached to an existing post-intro preparation. */
	private static function install_post_intro_feedback():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$sql="CREATE TABLE {$p}post_intro_feedback (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,preparation_id bigint unsigned NOT NULL,intro_lesson_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,feedback_reason varchar(32) NOT NULL,feedback_comment varchar(1000) NULL,contact_requested tinyint(1) NOT NULL DEFAULT 0,continuation_choice varchar(24) NOT NULL,continuation_decision varchar(32) NULL,canonical_decision_id bigint unsigned NULL,follow_up_status varchar(24) NOT NULL DEFAULT 'new',feedback_version int unsigned NOT NULL DEFAULT 1,assigned_staff_user_id bigint unsigned NULL,last_contact_at datetime NULL,follow_up_notes text NULL,outcome varchar(255) NULL,submitted_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY preparation_id(preparation_id),KEY follow_up(follow_up_status,submitted_at),KEY feedback_reason(feedback_reason),KEY contact_requested(contact_requested),KEY student_id(student_id),KEY intro_lesson_id(intro_lesson_id)) ENGINE=InnoDB $c";
		dbDelta($sql);
		if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: post_intro_feedback');
	}
	private static function verify_post_intro_feedback_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $table=$p.'post_intro_feedback';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing post_intro_feedback');
		if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: post_intro_feedback must use InnoDB');
		foreach(array('uid','preparation_id','intro_lesson_id','student_id','teacher_id','course_id','feedback_reason','feedback_comment','contact_requested','continuation_choice','continuation_decision','canonical_decision_id','follow_up_status','feedback_version','assigned_staff_user_id','last_contact_at','follow_up_notes','outcome','submitted_at','created_at','created_by','updated_at','updated_by') as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing post_intro_feedback.'.$column);
		if(!self::has_index($table,'preparation_id',true)||!self::has_index($table,'follow_up',false)||!self::has_index($table,'feedback_reason',false)||!self::has_index($table,'contact_requested',false)||!self::has_index($table,'intro_lesson_id',false))throw new \RuntimeException('Migration verification failed: post_intro_feedback indexes');
	}

	/** Additive proof of a Teacher-owned recurring-slot approval outside published hours. */
	private static function install_intro_recurring_slot_override():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$sql="CREATE TABLE {$p}booking_request_recurring_slot_overrides (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,confirmation_id bigint unsigned NOT NULL,booking_request_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,actor_type varchar(16) NOT NULL,actor_id bigint unsigned NOT NULL,authority_basis varchar(64) NOT NULL,schedule_timezone varchar(64) NOT NULL,local_wall_date date NOT NULL,local_wall_time time NOT NULL,starts_at_utc datetime NOT NULL,ends_at_utc datetime NOT NULL,evidence_reference_digest char(64) NOT NULL,recorded_at datetime NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY confirmation_slot(confirmation_id,starts_at_utc,ends_at_utc),KEY booking_request_id(booking_request_id),KEY teacher_id(teacher_id),KEY authority_basis(authority_basis)) ENGINE=InnoDB $c";
		dbDelta(self::dbdelta_sql($sql));
		if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: intro recurring-slot override');
	}
	private static function verify_intro_recurring_slot_override_schema():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_booking_request_recurring_slot_overrides';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing intro recurring-slot overrides');
		if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: intro recurring-slot overrides must use InnoDB');
		foreach(array('uid','confirmation_id','booking_request_id','teacher_id','actor_type','actor_id','authority_basis','schedule_timezone','local_wall_date','local_wall_time','starts_at_utc','ends_at_utc','evidence_reference_digest','recorded_at','created_at') as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing intro recurring-slot override.'.$column);
		if(!self::has_index_columns($table,'confirmation_slot',true,array('confirmation_id','starts_at_utc','ends_at_utc')))throw new \RuntimeException('Migration verification failed: intro recurring-slot override uniqueness');
		foreach(array('email','phone','mobile','token','secret','payload') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '%{$forbidden}%'"))throw new \RuntimeException('Migration verification failed: intro recurring-slot overrides must stay contact-free and secret-free');
	}

	/**
	 * Telnyx provider integration (Schema 057): provider template discovery, outbound message
	 * correlation and idempotent webhook receipts.
	 *
	 * Additive only. Provider message ids are never stored raw; the correlation columns hold keyed
	 * digests. No contact value, rendered message body or provider payload is persisted here. The
	 * captured template text is the static provider template with positional placeholders, never a
	 * rendered message.
	 */
	private static function install_telnyx_provider_events():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}telnyx_templates (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,provider varchar(24) NOT NULL,template_name varchar(191) NOT NULL,language varchar(16) NOT NULL,provider_template_id varchar(191) NULL,category varchar(24) NOT NULL,status varchar(24) NOT NULL,event_key varchar(96) NULL,audience varchar(16) NULL,variable_order varchar(255) NULL,template_text text NULL,last_verified_at datetime NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY provider_template(provider,template_name,language),KEY event_lookup(event_key,language,status)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}telnyx_messages (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,provider varchar(24) NOT NULL,channel varchar(16) NOT NULL,message_reference_digest char(64) NOT NULL,notification_id bigint unsigned NOT NULL,attempt_id bigint unsigned NOT NULL,provider_template_name varchar(191) NULL,provider_template_language varchar(16) NULL,state varchar(16) NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY message_reference(message_reference_digest),KEY notification_attempt(notification_id,attempt_id),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}telnyx_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,provider varchar(24) NOT NULL,event_reference_digest char(64) NOT NULL,event_type varchar(64) NOT NULL,message_reference_digest char(64) NULL,notification_id bigint unsigned NULL,attempt_id bigint unsigned NULL,delivery_state varchar(16) NULL,outcome_code varchar(64) NOT NULL,occurred_at datetime NOT NULL,received_at datetime NOT NULL,processed_at datetime NULL,replay_count int unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY event_reference(event_reference_digest),KEY event_type(event_type),KEY message_reference(message_reference_digest),KEY notification(notification_id)) ENGINE=InnoDB $c",
		);
		foreach($tables as $sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: telnyx provider events');}
	}
	/** Fail closed unless the provider tables are the additive, digest-only stores they declare. */
	private static function verify_telnyx_provider_events_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$specs=array(
			'telnyx_templates'=>array('uid','provider','template_name','language','provider_template_id','category','status','event_key','audience','variable_order','template_text','last_verified_at','created_at','updated_at'),
			'telnyx_messages'=>array('uid','provider','channel','message_reference_digest','notification_id','attempt_id','provider_template_name','provider_template_language','state','created_at','updated_at'),
			'telnyx_events'=>array('uid','provider','event_reference_digest','event_type','message_reference_digest','notification_id','attempt_id','delivery_state','outcome_code','occurred_at','received_at','processed_at','replay_count'),
		);
		foreach($specs as $table=>$columns){
			$name=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$name))!==$name)throw new \RuntimeException('Migration verification failed: missing '.$table);
			foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$name} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			if($wpdb->get_row("SHOW COLUMNS FROM {$name} LIKE '%phone%'")||$wpdb->get_row("SHOW COLUMNS FROM {$name} LIKE '%body%'")||$wpdb->get_row("SHOW COLUMNS FROM {$name} LIKE '%payload%'"))throw new \RuntimeException('Migration verification failed: provider tables must stay contact-free and payload-free');
		}
		foreach(array(
			array('telnyx_templates','provider_template',true),
			array('telnyx_messages','message_reference',true),
			array('telnyx_messages','notification_attempt',false),
			array('telnyx_events','event_reference',true),
			array('telnyx_events','message_reference',false),
		) as $index)if(!self::has_index($p.$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: '.$index[0].'.'.$index[1]);
		foreach(array(array('telnyx_messages','message_reference_digest'),array('telnyx_events','event_reference_digest')) as $shape){
			$found=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");
			if(!$found||strtolower((string)$found->Type)!=='char(64)'||$found->Null!=='NO')throw new \RuntimeException('Migration verification failed: provider reference digest '.$shape[0].'.'.$shape[1]);
		}
	}

	/**
	 * Capture the provider's static template text for the read-only administration comparison.
	 *
	 * The value is the Meta/Telnyx template with positional placeholders (for example `{{1}}`),
	 * never a rendered message. Discovery already reads it to verify the variable contract; this
	 * migration makes that same reviewed text visible to an administrator.
	 */
	private static function install_telnyx_template_text():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_telnyx_templates';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing telnyx_templates');
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'template_text'")){
			if($wpdb->query("ALTER TABLE {$table} ADD COLUMN template_text text NULL AFTER variable_order")===false)throw new \RuntimeException('Migration operation failed: telnyx template text');
		}
	}

	/** The captured text is optional (an older row has none) but must never become a rendered body. */
	private static function verify_telnyx_template_text_schema():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_telnyx_templates';
		$found=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'template_text'");
		if(!$found||strtolower((string)$found->Type)!=='text'||$found->Null!=='YES')throw new \RuntimeException('Migration verification failed: telnyx_templates.template_text');
		foreach(array('phone','payload','rendered_body','message_body') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '%{$forbidden}%'"))throw new \RuntimeException('Migration verification failed: telnyx template text must stay contact-free and payload-free');
	}

	/**
	 * Provider receipt evidence (Schema 083): distinguish a true operator test from a real tracked
	 * hand-off, and retain the provider's bounded failure reason.
	 *
	 * Booking/manual/event-owned sends have no canonical attempt, so attempt_id 0 alone always looked
	 * like a test and every real receipt was labelled test_delivery. The kind column is the explicit
	 * discriminator; legacy rows are backfilled from the shape they were written with.
	 */
	private static function install_telnyx_receipt_evidence():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $messages=$p.'telnyx_messages'; $events=$p.'telnyx_events';
		foreach(array($messages,$events) as $table)if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing '.$table);
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$messages} LIKE 'correlation_kind'")){
			if($wpdb->query("ALTER TABLE {$messages} ADD COLUMN correlation_kind varchar(16) NOT NULL DEFAULT 'canonical' AFTER attempt_id")===false)throw new \RuntimeException('Migration operation failed: telnyx message correlation kind');
		}
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE 'failure_code'")){
			if($wpdb->query("ALTER TABLE {$events} ADD COLUMN failure_code varchar(64) NULL AFTER delivery_state")===false)throw new \RuntimeException('Migration operation failed: telnyx event failure code');
		}
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE 'failure_detail'")){
			if($wpdb->query("ALTER TABLE {$events} ADD COLUMN failure_detail varchar(240) NULL AFTER failure_code")===false)throw new \RuntimeException('Migration operation failed: telnyx event failure detail');
		}
		$backfill="UPDATE {$messages} SET correlation_kind=CASE WHEN attempt_id=0 AND notification_id=0 THEN 'test' WHEN attempt_id=0 THEN 'tracked' ELSE 'canonical' END WHERE correlation_kind='canonical'";
		if($wpdb->query($backfill)===false)throw new \RuntimeException('Migration operation failed: telnyx correlation kind backfill');
	}

	/** The receipt ledger stays contact-free and payload-free; only a bounded provider reason is kept. */
	private static function verify_telnyx_receipt_evidence_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$kind=$wpdb->get_row("SHOW COLUMNS FROM {$p}telnyx_messages LIKE 'correlation_kind'");
		if(!$kind||strtolower((string)$kind->Type)!=='varchar(16)'||strtoupper((string)$kind->Null)!=='NO'||(string)$kind->Default!=='canonical')throw new \RuntimeException('Migration verification failed: telnyx_messages.correlation_kind');
		foreach(array('failure_code'=>'varchar(64)','failure_detail'=>'varchar(240)') as $column=>$type){
			$found=$wpdb->get_row("SHOW COLUMNS FROM {$p}telnyx_events LIKE '{$column}'");
			if(!$found||strtolower((string)$found->Type)!==$type||strtoupper((string)$found->Null)!=='YES')throw new \RuntimeException('Migration verification failed: telnyx_events.'.$column);
		}
		foreach(array('telnyx_messages','telnyx_events') as $table)foreach(array('phone','payload','message_body','rendered_body') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '%{$forbidden}%'"))throw new \RuntimeException('Migration verification failed: telnyx receipt evidence must stay contact-free and payload-free');
	}

	/**
	 * Correlation scope (Schema 084): separate the independent numeric id namespaces that share the
	 * provider message table. Booking, reschedule, term, portal and allocation queues all reuse small
	 * ids; an unscoped lookup let one queue's id make another queue's send look already delivered.
	 *
	 * Legacy rows are classified from their provider template's catalogue event. Rows whose template
	 * is not registry-owned stay empty, which keeps the old lookup behaviour for them only.
	 */
	private static function install_telnyx_correlation_scope():void{
		global $wpdb; $messages=$wpdb->prefix.'dzn_telnyx_messages';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$messages))!==$messages)throw new \RuntimeException('Migration verification failed: missing telnyx_messages');
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$messages} LIKE 'correlation_scope'")){
			if($wpdb->query("ALTER TABLE {$messages} ADD COLUMN correlation_scope varchar(32) NOT NULL DEFAULT '' AFTER correlation_kind")===false)throw new \RuntimeException('Migration operation failed: telnyx correlation scope');
		}
		// The retired provider registry is frozen here so this forward-only migration remains
		// replayable on an old database after the live Telnyx classes are removed.
		$legacy=array(
			'delnavazan_intro_confirmed_v4_fa'=>'booking.confirmed.student',
			'delnavazan_intro_cancelled_fa'=>'booking.cancelled.student',
			'delnavazan_intro_rescheduled_v2_fa'=>'booking.rescheduled.student',
			'delnavazan_class_reminder_v3_fa'=>'lesson.reminder.student',
			'delnavazan_intro_reminder_v6_fa'=>'booking.intro_reminder.student',
			'delnavazan_reschedule_request_v3_fa'=>'reschedule.change.proposed.student',
			'delnavazan_enrolment_confirmation_v3_fa'=>'post_intro.activated.student',
			'delnavazan_enrolment_ready_v4_fa'=>'post_intro.invitation.student',
			'delnavazan_term_renewal_reminder_v3_fa'=>'renewal.reminder.student',
			'delnavazan_payment_due_v3_fa'=>'renewal.manual_payment_required.student',
			'delnavazan_payment_received_v3_fa'=>'payment.recovered.student',
			'delnavazan_class_cancelled_v3_fa'=>'lesson.cancelled.student',
			'delnavazan_teacher_new_booking_v2_fa'=>'booking.new.teacher',
			'delnavazan_admin_new_intro_v5_fa'=>'booking.submitted.admin',
			'delnavazan_reschedule_rejected_v3_fa'=>'reschedule.change.rejected.student',
			'delnavazan_payment_failed_student_v2_fa'=>'payment.failed.student',
			'delnavazan_refund_resolved_student_v3_fa'=>'refund.resolved.student',
			'delnavazan_refund_review_required_student_v3_fa'=>'refund.review_required.student',
			'delnavazan_renewal_guarantee_deadline_approaching_student_v3_fa'=>'renewal.guarantee_deadline_approaching.student',
			'delnavazan_renewal_term_lapsed_student_v4_fa'=>'renewal.term_lapsed.student',
			'delnavazan_reschedule_change_proposed_teacher_fa'=>'reschedule.change.proposed.teacher',
			'delnavazan_reschedule_change_rejected_teacher_fa'=>'reschedule.change.rejected.teacher',
			'delnavazan_reschedule_replacement_accepted_student_v2_fa'=>'reschedule.replacement.accepted.student',
			'delnavazan_reschedule_replacement_accepted_teacher_fa'=>'reschedule.replacement.accepted.teacher',
			'delnavazan_reschedule_replacement_cancelled_student_v2_fa'=>'reschedule.replacement.cancelled.student',
			'delnavazan_reschedule_replacement_cancelled_teacher_fa'=>'reschedule.replacement.cancelled.teacher',
			'delnavazan_reschedule_replacement_proposed_student_v2_fa'=>'reschedule.replacement.proposed.student',
			'delnavazan_reschedule_replacement_proposed_teacher_fa'=>'reschedule.replacement.proposed.teacher',
			'delnavazan_reschedule_replacement_rejected_student_v2_fa'=>'reschedule.replacement.rejected.student',
			'delnavazan_reschedule_replacement_rejected_teacher_fa'=>'reschedule.replacement.rejected.teacher',
			'delnavazan_enrolment_followup_v3_fa'=>'post_intro.survey.student',
		);
		foreach($legacy as $name=>$event){
			$scope=self::correlationScopeForEvent($event);
			if($scope==='')continue;
			if($wpdb->query($wpdb->prepare("UPDATE {$messages} SET correlation_scope=%s WHERE provider_template_name=%s AND correlation_scope=''",$scope,$name))===false)throw new \RuntimeException('Migration operation failed: telnyx correlation scope backfill');
		}
	}

	private static function correlationScopeForEvent(string $event):string{
		if($event==='booking.submitted.admin')return 'event_once';
		if(str_starts_with($event,'reschedule.'))return 'reschedule_notification';
		if($event==='renewal.reminder.student')return 'renewal_term';
		if(str_starts_with($event,'booking.')||str_starts_with($event,'post_intro.'))return 'booking_notification';
		if(str_starts_with($event,'payment.')||str_starts_with($event,'refund.')||str_starts_with($event,'lesson.')||str_starts_with($event,'renewal.'))return 'portal_notification';
		return 'manual';
	}

	private static function verify_telnyx_correlation_scope_schema():void{
		global $wpdb; $messages=$wpdb->prefix.'dzn_telnyx_messages';
		$scope=$wpdb->get_row("SHOW COLUMNS FROM {$messages} LIKE 'correlation_scope'");
		if(!$scope||strtolower((string)$scope->Type)!=='varchar(32)'||strtoupper((string)$scope->Null)!=='NO'||(string)$scope->Default!=='')throw new \RuntimeException('Migration verification failed: telnyx_messages.correlation_scope');
		foreach(array('phone','payload','message_body','rendered_body') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$messages} LIKE '%{$forbidden}%'"))throw new \RuntimeException('Migration verification failed: telnyx correlation scope must stay contact-free and payload-free');
	}

	/**
	 * Teacher statement disbursement evidence (Schema 085).
	 *
	 * The payment event is the statement's settlement fact, so its own row records the paid
	 * amount, currency, method, account label and note. A reversal is a second event that names
	 * the payment it reverses; neither row is ever rewritten. No bank-account or card data is
	 * stored.
	 */
	private static function install_teacher_statement_disbursements():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_finance_statement_events';
		$columns=array(
			'amount_minor'=>"bigint unsigned NULL",
			'currency'=>"char(3) NULL",
			'method_code'=>"varchar(32) NULL",
			'account_label'=>"varchar(191) NULL",
			'reverses_event_id'=>"bigint unsigned NULL",
			'note'=>"text NULL",
		);
		foreach($columns as $column=>$definition){
			if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))continue;
			if($wpdb->query("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}")===false)throw new \RuntimeException('Migration operation failed: teacher statement disbursement '.$column);
		}
		if(!self::has_index($table,'reverses_event',false)&&$wpdb->query("ALTER TABLE {$table} ADD KEY reverses_event (reverses_event_id)")===false)throw new \RuntimeException('Migration operation failed: teacher statement reversal index');
	}

	private static function verify_teacher_statement_disbursements_schema():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_finance_statement_events';
		foreach(array('amount_minor'=>'bigint unsigned','currency'=>'char(3)','method_code'=>'varchar(32)','account_label'=>'varchar(191)','reverses_event_id'=>'bigint unsigned','note'=>'text') as $column=>$type){
			$row=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'");
			$actual=$row===null?'':strtolower((string)$row->Type);
			$shape=$type==='bigint unsigned'?self::is_bigint_unsigned_type($actual):$actual===$type;
			if(!$row||!$shape||strtoupper((string)$row->Null)!=='YES')throw new \RuntimeException('Migration verification failed: teacher statement disbursement '.$column);
		}
		if(!self::has_index($table,'reverses_event',false))throw new \RuntimeException('Migration verification failed: teacher statement reversal index');
	}

	/** Preserve sealed notification envelopes while allowing the current cipher identifier. */
	private static function install_notification_cipher_version_width():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array('notifications'=>'contact_cipher_version','notification_rendered_snapshots'=>'cipher_version') as $table=>$column){
			$wpdb->query("ALTER TABLE {$p}{$table} MODIFY COLUMN {$column} varchar(32) NULL");
			if($wpdb->last_error!=='')throw new \RuntimeException('Notification cipher width migration failed');
		}
	}
	private static function verify_notification_cipher_version_width():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array('notifications'=>'contact_cipher_version','notification_rendered_snapshots'=>'cipher_version') as $table=>$column){
			$row=$wpdb->get_row($wpdb->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME=%s',$p.$table,$column));
			if(!$row||strtolower((string)$row->COLUMN_TYPE)!=='varchar(32)')throw new \RuntimeException('Notification cipher width verification failed');
		}
	}
	/**
	 * Repair the single dashboard-managed Stripe TEST account whose authority reference predates the
	 * canonical account reference.
	 *
	 * Before the reference was unified, `StripeTestConfigurationService` registered the account with
	 * `account_reference='delnavazan-stripe-test'` while Checkout metadata carried the webhook selector
	 * `'stripe_test'`. `account_reference_digest` therefore never matched the value the provider returned
	 * and every verified webhook was refused as `unmapped_provider_account`. The migration is deliberately
	 * narrow: it rewrites only a row whose stored digest proves the known legacy plaintext, refuses a
	 * target digest that another account already claims (the unique key would collapse two accounts), and
	 * changes no live-mode row.
	 */
	private static function install_stripe_canonical_account_reference():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$legacy=\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference('delnavazan-stripe-test');
		$canonical=\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference('stripe_test');
		$rows=$wpdb->get_results($wpdb->prepare(
			"SELECT id,account_reference_digest FROM {$p}payment_provider_accounts WHERE provider_key=%s AND mode=%s AND reference_code=%s",
			'stripe','test','stripe_test'
		))?:array();
		foreach($rows as $row){
			if(!hash_equals((string)$row->account_reference_digest,$legacy))continue;
			$collision=(int)$wpdb->get_var($wpdb->prepare(
				"SELECT COUNT(*) FROM {$p}payment_provider_accounts WHERE provider_key=%s AND mode=%s AND account_reference_digest=%s AND id<>%d",
				'stripe','test',$canonical,(int)$row->id
			));
			if($collision>0)throw new \RuntimeException('Stripe canonical account reference migration refused: digest collision');
			$updated=$wpdb->query($wpdb->prepare(
				"UPDATE {$p}payment_provider_accounts SET account_reference_digest=%s,account_version=account_version+1,updated_at=UTC_TIMESTAMP() WHERE id=%d AND account_reference_digest=%s",
				$canonical,(int)$row->id,$legacy
			));
			if($updated===false)throw new \RuntimeException('Stripe canonical account reference migration failed: '.$wpdb->last_error);
		}
		if($wpdb->last_error!=='')throw new \RuntimeException('Stripe canonical account reference migration failed: '.$wpdb->last_error);
	}
	private static function verify_stripe_canonical_account_reference():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$legacy=\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference('delnavazan-stripe-test');
		$remaining=(int)$wpdb->get_var($wpdb->prepare(
			"SELECT COUNT(*) FROM {$p}payment_provider_accounts WHERE provider_key='stripe' AND mode='test' AND reference_code='stripe_test' AND account_reference_digest=%s",
			$legacy
		));
		if($wpdb->last_error!==''||$remaining!==0)throw new \RuntimeException('Stripe canonical account reference verification failed');
	}
	/** Synchronise the compatibility column from the canonical active principal link. */
	private static function install_teacher_principal_projection_repair():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$updated=$wpdb->query("UPDATE {$p}teachers t INNER JOIN {$p}teacher_principal_links l ON l.teacher_id=t.id AND l.status='active' AND l.revoked_at IS NULL SET t.wordpress_user_id=l.wordpress_user_id");
		if($updated===false)throw new \RuntimeException('Teacher principal projection repair failed');
		self::verify_teacher_principal_projection();
	}
	private static function verify_teacher_principal_projection():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$mismatch=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}teacher_principal_links l INNER JOIN {$p}teachers t ON t.id=l.teacher_id WHERE l.status='active' AND l.revoked_at IS NULL AND (t.wordpress_user_id IS NULL OR t.wordpress_user_id<>l.wordpress_user_id)");
		if($wpdb->last_error!==''||$mismatch!==0)throw new \RuntimeException('Migration verification failed: Teacher principal projection');
	}
	/** Grant the read-only Teacher role to every WP account the portal would admit as an active teacher principal. */
	private static function install_teacher_principal_role_backfill():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		if(!get_role('dzn_teacher'))throw new \RuntimeException('Teacher principal role backfill requires the dzn_teacher role');
		$userIds=$wpdb->get_col("SELECT DISTINCT l.wordpress_user_id FROM {$p}teacher_principal_links l INNER JOIN {$p}teacher_onboarding_states o ON o.teacher_id=l.teacher_id INNER JOIN {$p}teachers t ON t.id=l.teacher_id INNER JOIN {$p}teacher_availability_profiles p ON p.teacher_id=t.id AND p.status='active' AND p.timezone=t.timezone INNER JOIN {$p}teacher_availability_rules r ON r.profile_id=p.id AND r.teacher_id=t.id AND r.status='active' AND r.timezone=p.timezone AND r.state IN ('preferred','requestable') WHERE l.wordpress_user_id IS NOT NULL AND l.status='active' AND l.revoked_at IS NULL AND o.state='active' AND o.readiness_state='ready' AND t.status='active' AND t.archived_at IS NULL");
		if($wpdb->last_error!=='')throw new \RuntimeException('Teacher principal role backfill read failed: '.$wpdb->last_error);
		foreach((array)$userIds as $userId){
			$user=get_user_by('id',(int)$userId);
			if($user&&!in_array('dzn_teacher',(array)$user->roles,true)){$user->add_role('dzn_teacher');}
		}
		self::verify_teacher_principal_role_backfill();
	}
	private static function verify_teacher_principal_role_backfill():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$userIds=$wpdb->get_col("SELECT DISTINCT l.wordpress_user_id FROM {$p}teacher_principal_links l INNER JOIN {$p}teacher_onboarding_states o ON o.teacher_id=l.teacher_id INNER JOIN {$p}teachers t ON t.id=l.teacher_id INNER JOIN {$p}teacher_availability_profiles p ON p.teacher_id=t.id AND p.status='active' AND p.timezone=t.timezone INNER JOIN {$p}teacher_availability_rules r ON r.profile_id=p.id AND r.teacher_id=t.id AND r.status='active' AND r.timezone=p.timezone AND r.state IN ('preferred','requestable') WHERE l.wordpress_user_id IS NOT NULL AND l.status='active' AND l.revoked_at IS NULL AND o.state='active' AND o.readiness_state='ready' AND t.status='active' AND t.archived_at IS NULL");
		if($wpdb->last_error!=='')throw new \RuntimeException('Teacher principal role backfill verification read failed: '.$wpdb->last_error);
		foreach((array)$userIds as $userId){
			$user=get_user_by('id',(int)$userId);
			if($user&&!in_array('dzn_teacher',(array)$user->roles,true))throw new \RuntimeException('Teacher principal role backfill verification failed: user '.$userId.' still lacks dzn_teacher');
		}
	}
	/**
	 * Direct (no-intro) term renewal authority.
	 *
	 * Additive only. An offer and a recurring pattern may now be anchored on an existing canonical
	 * term instead of an introductory continuation case, so a term created without an introduction
	 * can be paid and join the recurring renewal chain. The introductory provenance columns become
	 * nullable and the direct anchor columns are added; no existing row is rewritten and the
	 * source_slot_authority_id unique key is retained (MySQL permits multiple NULLs).
	 */
	private static function install_direct_term_renewal_authority():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$offers=$p.'commercial_offers'; $patterns=$p.'commercial_recurring_patterns';
		foreach(array(
			"ALTER TABLE {$offers} MODIFY continuation_case_id bigint unsigned NULL",
			"ALTER TABLE {$offers} MODIFY intro_lesson_id bigint unsigned NULL",
			"ALTER TABLE {$patterns} MODIFY source_slot_authority_id bigint unsigned NULL",
			"ALTER TABLE {$patterns} MODIFY intro_lesson_id bigint unsigned NULL",
		) as $sql){
			if($wpdb->query($sql)===false)throw new \RuntimeException('Direct term renewal migration failed: '.$wpdb->last_error);
		}
		foreach(array(
			array($offers,'anchor_term_id','bigint unsigned NULL'),
			array($patterns,'anchor_term_id','bigint unsigned NULL'),
			array($patterns,'anchor_schedule_version_id','bigint unsigned NULL'),
		) as $add){
			list($table,$column,$type)=$add;
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'")){
				if($wpdb->query("ALTER TABLE {$table} ADD COLUMN {$column} {$type}")===false)throw new \RuntimeException('Direct term renewal migration failed: '.$wpdb->last_error);
			}
		}
		self::verify_direct_term_renewal_authority_schema();
	}
	private static function verify_direct_term_renewal_authority_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$offers=$p.'commercial_offers'; $patterns=$p.'commercial_recurring_patterns';
		foreach(array('continuation_case_id','intro_lesson_id','anchor_term_id') as $column){
			$row=$wpdb->get_row("SHOW COLUMNS FROM {$offers} LIKE '{$column}'");
			if(!$row||$row->Null!=='YES')throw new \RuntimeException('Direct term renewal schema requires nullable commercial_offers.'.$column);
		}
		foreach(array('source_slot_authority_id','intro_lesson_id','anchor_term_id','anchor_schedule_version_id') as $column){
			$row=$wpdb->get_row("SHOW COLUMNS FROM {$patterns} LIKE '{$column}'");
			if(!$row||$row->Null!=='YES')throw new \RuntimeException('Direct term renewal schema requires nullable commercial_recurring_patterns.'.$column);
		}
	}
	/**
	 * Direct (no-intro) enrolment authority.
	 *
	 * Additive only. A canonical enrolment may now be established directly by an administrator
	 * without an accepted_service_arrangements ancestor, so an operator can create a renewal term
	 * and classes without an introductory booking. The provenance is carried by a new nullable
	 * `enrolments.direct_source` marker (never inferred from a NULL accepted_service_arrangement_id),
	 * and idempotency lives in a dedicated `enrolment_direct_commands` table (the conversion command
	 * table requires accepted_service_arrangement_id NOT NULL, which a direct command cannot satisfy).
	 */
	private static function install_direct_enrolment_authority():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$enrolments=$p.'enrolments';
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$enrolments} LIKE 'direct_source'")){
			if($wpdb->query("ALTER TABLE {$enrolments} ADD COLUMN direct_source varchar(32) NULL")===false)throw new \RuntimeException('Direct enrolment migration failed: '.$wpdb->last_error);
		}
		dbDelta(self::dbdelta_sql("CREATE TABLE {$p}enrolment_direct_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,enrolment_id bigint unsigned NOT NULL,operation varchar(48) NOT NULL,direct_source varchar(32) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),UNIQUE KEY enrolment_id(enrolment_id)) ENGINE=InnoDB $c"));
		if($wpdb->last_error!=='')throw new \RuntimeException('Direct enrolment migration failed: '.$wpdb->last_error);
		self::verify_direct_enrolment_authority_schema();
	}
	private static function verify_direct_enrolment_authority_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$enrolments=$p.'enrolments';
		$column=$wpdb->get_row("SHOW COLUMNS FROM {$enrolments} LIKE 'direct_source'");
		if(!$column||$column->Null!=='YES')throw new \RuntimeException('Direct enrolment schema requires nullable enrolments.direct_source');
		$table=$p.'enrolment_direct_commands';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Direct enrolment schema missing enrolment_direct_commands');
		foreach(array('uid','command_key_digest','command_payload_digest','enrolment_id','operation','direct_source','created_at','created_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Direct enrolment schema missing enrolment_direct_commands.'.$column);
	}
	/**
	 * Direct-Term renewal activation dispatch.
	 *
	 * Additive only. A settled direct-Term payment enqueues a durable, leased activation job that
	 * chains capacity claim → term funding bind → recurring-enrolment establish through the same
	 * least-privilege automation principal pattern the post-intro flow uses. No canonical truth is
	 * rewritten here; this table only owns the dispatch workflow state.
	 */
	private static function install_direct_term_activation():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		dbDelta(self::dbdelta_sql("CREATE TABLE {$p}direct_term_activation_jobs (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,purchase_id bigint unsigned NOT NULL,term_id bigint unsigned NOT NULL,offer_id bigint unsigned NOT NULL,entitlement_id bigint unsigned NOT NULL,state varchar(24) NOT NULL,attempt_count int unsigned NOT NULL DEFAULT 0,next_attempt_at datetime NULL,lease_token_digest char(64) NULL,lease_expires_at datetime NULL,last_error_code varchar(64) NULL,last_error_detail varchar(500) NULL,completed_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY entitlement_id(entitlement_id),UNIQUE KEY purchase_id(purchase_id),KEY dispatch_state(state,next_attempt_at),KEY term_id(term_id)) ENGINE=InnoDB $c"));
		if($wpdb->last_error!=='')throw new \RuntimeException('Direct term activation migration failed: '.$wpdb->last_error);
		self::verify_direct_term_activation_schema();
	}
	private static function verify_direct_term_activation_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$table=$p.'direct_term_activation_jobs';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: missing direct_term_activation_jobs');
		foreach(array('uid','purchase_id','term_id','offer_id','entitlement_id','state','attempt_count','next_attempt_at','lease_token_digest','lease_expires_at','last_error_code','last_error_detail','completed_at','created_at','updated_at')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: direct_term_activation_jobs.'.$column);
		foreach(array(array('uid',true,array('uid')),array('entitlement_id',true,array('entitlement_id')),array('purchase_id',true,array('purchase_id')),array('dispatch_state',false,array('state','next_attempt_at')))as$index)if(!self::has_index_columns($table,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: direct term activation index '.$index[0]);
	}
	/** Durable pending request delivery; intentionally separate from confirmed Lessons and provider projections. */
	private static function install_booking_allocation():void{
		global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		foreach(array(
			"CREATE TABLE {$p}booking_allocation_offers (id bigint unsigned NOT NULL AUTO_INCREMENT,booking_request_id bigint unsigned NOT NULL,delivery_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,requested_time_id bigint unsigned NOT NULL,offer_sequence int unsigned NOT NULL,state varchar(24) NOT NULL,active_slot tinyint unsigned NULL,match_strength varchar(16) NOT NULL,offered_at datetime NOT NULL,deadline_at datetime NOT NULL,responded_at datetime NULL,reason_code varchar(64) NULL,expiry_notified_at datetime NULL,PRIMARY KEY(id),UNIQUE KEY request_sequence(booking_request_id,offer_sequence),UNIQUE KEY request_teacher(booking_request_id,teacher_id),UNIQUE KEY request_active(booking_request_id,active_slot),KEY due(state,deadline_at),KEY delivery_id(delivery_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}booking_allocation_cursors (course_id bigint unsigned NOT NULL,last_teacher_id bigint unsigned NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(course_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}booking_allocation_alerts (id bigint unsigned NOT NULL AUTO_INCREMENT,booking_request_id bigint unsigned NOT NULL,kind varchar(24) NOT NULL,reason_code varchar(64) NOT NULL,priority varchar(16) NOT NULL,state varchar(16) NOT NULL,created_at datetime NOT NULL,resolved_at datetime NULL,notified_at datetime NULL,PRIMARY KEY(id),UNIQUE KEY request_kind(booking_request_id,kind),KEY queue(state,priority,created_at)) ENGINE=InnoDB $c"
			,"CREATE TABLE {$p}booking_allocation_notifications (id bigint unsigned NOT NULL AUTO_INCREMENT,offer_id bigint unsigned NOT NULL,state varchar(16) NOT NULL,attempt_count int unsigned NOT NULL DEFAULT 0,next_attempt_at datetime NULL,lease_expires_at datetime NULL,last_error_code varchar(64) NULL,handed_off_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY offer_id(offer_id),KEY dispatch(state,next_attempt_at,lease_expires_at)) ENGINE=InnoDB $c"
		) as $sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Booking allocation migration failed: '.$wpdb->last_error);}
	}
	private static function verify_booking_allocation_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		foreach(array('booking_allocation_offers','booking_allocation_cursors','booking_allocation_alerts','booking_allocation_notifications') as $name)if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$p.$name))!==$p.$name)throw new \RuntimeException('Booking allocation schema missing '.$name);
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}booking_allocation_alerts LIKE 'notified_at'"))throw new \RuntimeException('Booking allocation notification marker missing');
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}booking_allocation_offers LIKE 'expiry_notified_at'"))throw new \RuntimeException('Booking allocation expiry marker missing');
		foreach(array(array('booking_allocation_offers','request_sequence',true,array('booking_request_id','offer_sequence')),array('booking_allocation_offers','request_active',true,array('booking_request_id','active_slot')),array('booking_allocation_alerts','request_kind',true,array('booking_request_id','kind'))) as $index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Booking allocation index missing '.$index[1]);
		// Schema 081 widens the per-Teacher offer key with the requested-time set.
		// This verifier also runs before 081 in the ordered migration loop, so it
		// must accept both the pre-081 and the post-081 shape.
		$versioned=$wpdb->get_row("SHOW COLUMNS FROM {$p}booking_allocation_offers LIKE 'time_set_version'")!==null;
		$teacherIndex=$versioned?array('request_teacher_version',array('booking_request_id','teacher_id','time_set_version')):array('request_teacher',array('booking_request_id','teacher_id'));
		if(!self::has_index_columns($p.'booking_allocation_offers',$teacherIndex[0],true,$teacherIndex[1]))throw new \RuntimeException('Booking allocation index missing '.$teacherIndex[0]);
	}
	private static function install_booking_teacher_delivery():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		$sql="CREATE TABLE {$p}booking_request_teacher_deliveries (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,booking_request_id bigint unsigned NOT NULL,requested_time_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,state varchar(24) NOT NULL,match_strength varchar(16) NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,responded_at datetime NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY booking_request_id(booking_request_id),UNIQUE KEY requested_time_id(requested_time_id),KEY teacher_state(teacher_id,state,created_at)) ENGINE=InnoDB $c";
		dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Booking Teacher delivery migration failed: '.$wpdb->last_error);
	}
	private static function verify_booking_teacher_delivery_schema():void{
		global $wpdb;$table=$wpdb->prefix.'dzn_booking_request_teacher_deliveries';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing booking_request_teacher_deliveries');
		foreach(array('uid','booking_request_id','requested_time_id','teacher_id','state','match_strength','created_at','updated_at') as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: booking Teacher delivery field '.$column);
		foreach(array(array('uid',true,array('uid')),array('booking_request_id',true,array('booking_request_id')),array('requested_time_id',true,array('requested_time_id')),array('teacher_state',false,array('teacher_id','state','created_at'))) as $index)if(!self::has_index_columns($table,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: booking Teacher delivery index '.$index[0]);
	}
	/** Durable Teacher decision, provider projection and student-notification state for introductory requests. */
	private static function install_booking_teacher_response():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		foreach(array(
			"CREATE TABLE {$p}booking_request_confirmations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,delivery_id bigint unsigned NOT NULL,booking_request_id bigint unsigned NOT NULL,requested_time_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,connection_id bigint unsigned NOT NULL,state varchar(24) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,starts_at_utc datetime NOT NULL,ends_at_utc datetime NOT NULL,schedule_timezone varchar(64) NOT NULL,local_wall_date date NOT NULL,local_wall_time time NOT NULL,provider_code varchar(32) NOT NULL,provider_event_digest char(64) NULL,failure_reason_code varchar(64) NULL,attempt_count int unsigned NOT NULL DEFAULT 0,next_attempt_at datetime NULL,confirmed_at datetime NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY delivery_id(delivery_id),KEY retry_state(state,next_attempt_at),KEY teacher_state(teacher_id,state),KEY provider_event(provider_code,provider_event_digest)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}booking_request_teacher_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,delivery_id bigint unsigned NOT NULL,operation varchar(24) NOT NULL,result_state varchar(24) NOT NULL,result_confirmation_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY delivery_operation(delivery_id,operation)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}booking_request_student_notifications (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,delivery_id bigint unsigned NOT NULL,confirmation_id bigint unsigned NULL,notification_kind varchar(24) NOT NULL,state varchar(16) NOT NULL,attempt_count int unsigned NOT NULL DEFAULT 0,next_attempt_at datetime NULL,lease_token_digest char(64) NULL,lease_expires_at datetime NULL,last_error_code varchar(64) NULL,handed_off_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY delivery_kind(delivery_id,notification_kind),KEY dispatch_state(state,next_attempt_at),KEY dispatch_lease(state,next_attempt_at,lease_expires_at)) ENGINE=InnoDB $c"
		) as $sql)dbDelta(self::dbdelta_sql($sql));
		if($wpdb->last_error!=='')throw new \RuntimeException('Booking Teacher response migration failed: '.$wpdb->last_error);
	}
	private static function verify_booking_teacher_response_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';$spec=array(
			'booking_request_confirmations'=>array('uid','delivery_id','booking_request_id','requested_time_id','teacher_id','connection_id','state','version','starts_at_utc','ends_at_utc','schedule_timezone','local_wall_date','local_wall_time','provider_code','provider_event_digest','failure_reason_code','attempt_count','next_attempt_at','confirmed_at'),
			'booking_request_teacher_commands'=>array('uid','command_key_digest','command_payload_digest','delivery_id','operation','result_state','result_confirmation_id','created_at','created_by'),
			'booking_request_student_notifications'=>array('uid','delivery_id','confirmation_id','notification_kind','state','attempt_count','next_attempt_at','lease_token_digest','lease_expires_at','last_error_code','handed_off_at'),
		);
		foreach($spec as $name=>$columns){$table=$p.$name;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing '.$name);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: booking response storage must use InnoDB');foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: booking response field '.$name.'.'.$column);}
		foreach(array(array('booking_request_confirmations','delivery_id',true,array('delivery_id')),array('booking_request_confirmations','retry_state',false,array('state','next_attempt_at')),array('booking_request_teacher_commands','command_key_digest',true,array('command_key_digest')),array('booking_request_student_notifications','delivery_kind',true,array('delivery_id','notification_kind')),array('booking_request_student_notifications','dispatch_state',false,array('state','next_attempt_at')),array('booking_request_student_notifications','dispatch_lease',false,array('state','next_attempt_at','lease_expires_at')))as $index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: booking response index '.$index[1]);
		foreach(array('provider_object_reference','join_uri_reference','access_token','refresh_token','client_secret','email')as $forbidden)foreach(array_keys($spec)as $name)if($wpdb->get_row("SHOW COLUMNS FROM {$p}{$name} LIKE '{$forbidden}'"))throw new \RuntimeException('Migration verification failed: raw booking response secret/contact storage forbidden');
		if($wpdb->get_row("SHOW COLUMNS FROM {$p}booking_request_student_notifications LIKE 'accepted_at'"))throw new \RuntimeException('Migration verification failed: mail handoff must not claim recipient acceptance');
	}
	/**
	 * Teacher-specific decline evidence (Schema 61 / migration 075).
	 *
	 * A decline is not a cancellation of the Student request. It records why one Teacher
	 * declined one request (and, for an assigned offer, the exact delivery anchor) so the
	 * opportunity board can avoid re-offering the same request to that Teacher. Additive
	 * only: no request, allocation, confirmation or Lesson state is changed here.
	 */
	private static function install_instrument_aware_availability():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		foreach(array(
			"ALTER TABLE {$p}teacher_availability_rules ADD COLUMN instrument_id bigint unsigned NULL AFTER teacher_id",
			"ALTER TABLE {$p}teacher_availability_rules DROP INDEX rule_identity",
			"ALTER TABLE {$p}teacher_availability_rules ADD UNIQUE KEY rule_identity_instrument(teacher_id,instrument_id,weekday,local_start_time,local_end_time,state,timezone)",
			"ALTER TABLE {$p}teacher_availability_rules ADD KEY teacher_instrument_weekday(teacher_id,instrument_id,weekday)",
			"ALTER TABLE {$p}teacher_availability_rules ADD KEY instrument_status(instrument_id,status)"
		) as $sql){ if(stripos($sql,'ADD COLUMN')!==false && $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM {$p}teacher_availability_rules LIKE 'instrument_id'"))){continue;} if(stripos($sql,'DROP INDEX')!==false && !self::has_index($p.'teacher_availability_rules','rule_identity',false)){continue;} if(stripos($sql,'ADD UNIQUE')!==false && self::has_index($p.'teacher_availability_rules','rule_identity_instrument',true)){continue;} if(stripos($sql,'ADD KEY')!==false && self::has_index($p.'teacher_availability_rules',str_contains($sql,'teacher_instrument_weekday')?'teacher_instrument_weekday':'instrument_status',false)){continue;} if($wpdb->query($sql)===false && stripos((string)$wpdb->last_error,'Duplicate')===false)throw new \RuntimeException('Instrument availability migration failed: '.$wpdb->last_error); }
		$sql="CREATE TABLE {$p}teacher_availability_instrument_states (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,instrument_id bigint unsigned NOT NULL,status varchar(16) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY teacher_instrument(teacher_id,instrument_id),KEY teacher_status(teacher_id,status),KEY instrument_status(instrument_id,status)) ENGINE=InnoDB {$c}";
		dbDelta($sql); if($wpdb->last_error!=='')throw new \RuntimeException('Instrument availability state migration failed: '.$wpdb->last_error);
	}
	private static function verify_instrument_aware_availability():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';foreach(array('instrument_id') as $column)if(!$wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM {$p}teacher_availability_rules LIKE %s",$column)))throw new \RuntimeException('Instrument availability migration verification failed');
		$table=$p.'teacher_availability_instrument_states';foreach(array('teacher_id','instrument_id','status','version','created_at','updated_at') as $column)if(!$wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s",$column)))throw new \RuntimeException('Instrument availability state verification failed');
	}
	private static function install_teacher_booking_declines():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$sql="CREATE TABLE {$p}booking_request_teacher_declines (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,booking_request_id bigint unsigned NOT NULL,delivery_id bigint unsigned NULL,teacher_id bigint unsigned NOT NULL,source varchar(16) NOT NULL,reason_code varchar(64) NOT NULL,reason_text varchar(1000) NULL,state varchar(16) NOT NULL DEFAULT 'active',created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY request_teacher(booking_request_id,teacher_id),KEY teacher_state(teacher_id,state,created_at),KEY request_state(booking_request_id,state)) ENGINE=InnoDB $c";
		dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Teacher booking decline migration failed: '.$wpdb->last_error);
	}
	private static function verify_teacher_booking_declines_schema():void{
		global $wpdb;$table=$wpdb->prefix.'dzn_booking_request_teacher_declines';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing booking_request_teacher_declines');
		if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: teacher booking decline storage must use InnoDB');
		foreach(array('uid','booking_request_id','delivery_id','teacher_id','source','reason_code','reason_text','state','created_at','updated_at')as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: teacher booking decline field '.$column);
		// Schema 081 widens the decline key with the requested-time set; accept
		// both shapes because this verifier also runs before 081.
		$versioned=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'time_set_version'")!==null;
		$teacherIndex=$versioned?array('request_teacher_version',array('booking_request_id','teacher_id','time_set_version')):array('request_teacher',array('booking_request_id','teacher_id'));
		if(!self::has_index_columns($table,$teacherIndex[0],true,$teacherIndex[1]))throw new \RuntimeException('Migration verification failed: teacher booking decline index '.$teacherIndex[0]);
		foreach(array(array('teacher_state',false,array('teacher_id','state','created_at')))as $index)if(!self::has_index_columns($table,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: teacher booking decline index '.$index[0]);
	}
	/** Add a recoverable, fenced lease to booking email hand-offs and correct legacy semantics. */
	private static function install_booking_notification_recovery():void{
		global $wpdb;$table=$wpdb->prefix.'dzn_booking_request_student_notifications';
		foreach(array('lease_token_digest'=>'char(64) NULL','lease_expires_at'=>'datetime NULL','handed_off_at'=>'datetime NULL')as $column=>$shape)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))if($wpdb->query("ALTER TABLE {$table} ADD COLUMN {$column} {$shape}")===false)throw new \RuntimeException('Booking notification recovery migration failed');
		if(!self::has_index($table,'dispatch_lease',false)&&$wpdb->query("ALTER TABLE {$table} ADD KEY dispatch_lease(state,next_attempt_at,lease_expires_at)")===false)throw new \RuntimeException('Booking notification recovery index failed');
		if($wpdb->query("UPDATE {$table} SET state='retryable',next_attempt_at=UTC_TIMESTAMP(),lease_token_digest=NULL,lease_expires_at=NULL,last_error_code='legacy_sending_recovered' WHERE state='sending'")===false)throw new \RuntimeException('Booking notification sending recovery failed');
		$legacyAccepted=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'accepted_at'");
		$handoff=$legacyAccepted?'COALESCE(accepted_at,updated_at)':'updated_at';
		if($wpdb->query("UPDATE {$table} SET state='handed_off',handed_off_at={$handoff} WHERE state='accepted'")===false)throw new \RuntimeException('Booking notification handoff correction failed');
		if($legacyAccepted&&$wpdb->query("ALTER TABLE {$table} DROP COLUMN accepted_at")===false)throw new \RuntimeException('Booking notification acceptance correction failed');
		self::quarantine_legacy_google_oauth_grants();
	}
	/** Install the exact Calendar + OpenID grant by revoking every earlier or broader grant. */
	private static function install_google_oauth_openid_subject():void{
		self::quarantine_legacy_google_oauth_grants();
	}
	/** Fail closed locally on every Google grant other than the exact current allowlist. */
	private static function quarantine_legacy_google_oauth_grants():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';$allowed='https://www.googleapis.com/auth/calendar.events openid';$reason='oauth_scope_reconsent_required';
		if($wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('Google OAuth scope migration transaction failed');
		try{
			if($wpdb->query($wpdb->prepare("UPDATE {$p}integration_oauth_authorizations SET authorization_state='rejected',consumed_at=COALESCE(consumed_at,UTC_TIMESTAMP()),consumption_result='scope_reconsent_required',failure_reason_code=%s WHERE provider_code='google_calendar' AND authorization_state='issued' AND (scope_snapshot IS NULL OR BINARY scope_snapshot <> BINARY %s)",$reason,$allowed))===false)throw new \RuntimeException('Google OAuth scope authorization quarantine failed');
			if($wpdb->query($wpdb->prepare("UPDATE {$p}integration_credentials k INNER JOIN {$p}integration_connections c ON c.id=k.connection_id SET k.state='quarantined',k.quarantined_at=COALESCE(k.quarantined_at,UTC_TIMESTAMP()),k.quarantine_reason_code=%s WHERE c.provider_code='google_calendar' AND k.state='active' AND (c.scope_snapshot IS NULL OR BINARY c.scope_snapshot <> BINARY %s)",$reason,$allowed))===false)throw new \RuntimeException('Google OAuth scope credential quarantine failed');
			if($wpdb->query($wpdb->prepare("UPDATE {$p}provider_identity_mappings m INNER JOIN {$p}integration_connections c ON c.id=m.connection_id SET m.mapping_state='revoked',m.active_slot=NULL,m.mapping_version=m.mapping_version+1,m.revoked_at=COALESCE(m.revoked_at,UTC_TIMESTAMP()),m.updated_at=UTC_TIMESTAMP() WHERE c.provider_code='google_calendar' AND m.mapping_state='verified' AND (c.scope_snapshot IS NULL OR BINARY c.scope_snapshot <> BINARY %s)",$allowed))===false)throw new \RuntimeException('Google OAuth scope identity quarantine failed');
			if($wpdb->query($wpdb->prepare("UPDATE {$p}integration_connections SET connection_state='disconnected',active_slot=NULL,connection_version=connection_version+1,failure_reason_code=%s,disconnected_at=COALESCE(disconnected_at,UTC_TIMESTAMP()),updated_at=UTC_TIMESTAMP() WHERE provider_code='google_calendar' AND connection_state IN ('authorizing','connected','refresh_failed') AND (scope_snapshot IS NULL OR BINARY scope_snapshot <> BINARY %s)",$reason,$allowed))===false)throw new \RuntimeException('Google OAuth scope connection quarantine failed');
			if($wpdb->query('COMMIT')===false)throw new \RuntimeException('Google OAuth scope migration commit failed');
		}catch(\Throwable $error){$wpdb->query('ROLLBACK');throw $error;}
	}
	private static function verify_google_oauth_scope_policy():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';$allowed='https://www.googleapis.com/auth/calendar.events openid';
		$unsafeConnections=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}integration_connections WHERE provider_code='google_calendar' AND connection_state IN ('authorizing','connected','refresh_failed') AND (scope_snapshot IS NULL OR BINARY scope_snapshot <> BINARY %s)",$allowed));
		$unsafeCredentials=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}integration_credentials k INNER JOIN {$p}integration_connections c ON c.id=k.connection_id WHERE c.provider_code='google_calendar' AND k.state='active' AND (c.scope_snapshot IS NULL OR BINARY c.scope_snapshot <> BINARY %s)",$allowed));
		$unsafeMappings=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_identity_mappings m INNER JOIN {$p}integration_connections c ON c.id=m.connection_id WHERE c.provider_code='google_calendar' AND m.mapping_state='verified' AND (c.scope_snapshot IS NULL OR BINARY c.scope_snapshot <> BINARY %s)",$allowed));
		$unsafeAuthorizations=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}integration_oauth_authorizations WHERE provider_code='google_calendar' AND authorization_state='issued' AND (scope_snapshot IS NULL OR BINARY scope_snapshot <> BINARY %s)",$allowed));
		if($wpdb->last_error!==''||$unsafeConnections!==0||$unsafeCredentials!==0||$unsafeMappings!==0||$unsafeAuthorizations!==0)throw new \RuntimeException('Migration verification failed: legacy Google OAuth grant still requires re-consent');
	}
	/** Add the durable automatic-charge instant omitted by historical migration 026. */
	private static function install_renewal_cycle_automatic_charge_at():void{
		global $wpdb;$table=$wpdb->prefix.'dzn_renewal_cycles';
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'automatic_charge_at'")&&$wpdb->query("ALTER TABLE {$table} ADD COLUMN automatic_charge_at datetime NULL AFTER boundary_derived_at")===false)throw new \RuntimeException('Renewal automatic-charge instant migration failed');
	}
	/** Expand the existing vault envelope identifier without modifying sealed values. */
	private static function install_payment_secret_cipher_version_width(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'dzn_payment_provider_secrets';
		$wpdb->query( "ALTER TABLE {$table} MODIFY COLUMN cipher_version varchar(32) NOT NULL" );
		if ( $wpdb->last_error !== '' ) throw new \RuntimeException( 'Payment secret cipher version migration failed' );
	}
	private static function verify_payment_secret_cipher_version_width(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'dzn_payment_provider_secrets';
		$column = $wpdb->get_row( $wpdb->prepare( 'SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $table, 'cipher_version' ) );
		if ( ! $column || strtolower( (string ) $column->COLUMN_TYPE ) !== 'varchar(32)' || $column->IS_NULLABLE !== 'NO' ) throw new \RuntimeException( 'Payment secret cipher version width verification failed' );
	}
	/** Additive ledger for Meta WhatsApp booking groups (migration 091). */
	private static function install_whatsapp_booking_groups():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		dbDelta(self::dbdelta_sql("CREATE TABLE {$p}whatsapp_booking_groups (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			confirmation_id bigint unsigned NOT NULL,
			delivery_id bigint unsigned NOT NULL,
			booking_request_id bigint unsigned NOT NULL,
			subject varchar(128) NOT NULL,
			state varchar(32) NOT NULL DEFAULT 'pending',
			request_id varchar(191) NULL,
			group_id varchar(191) NULL,
			invite_link varchar(512) NULL,
			attempt_count int unsigned NOT NULL DEFAULT 0,
			next_attempt_at datetime NULL,
			last_error_code varchar(64) NULL,
			welcome_state varchar(64) NOT NULL DEFAULT 'pending',
			student_invite_state varchar(64) NOT NULL DEFAULT 'pending',
			teacher_invite_state varchar(64) NOT NULL DEFAULT 'pending',
			admin_alerted_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY confirmation(confirmation_id),
			KEY dispatch(state,next_attempt_at),
			KEY request_id(request_id),
			KEY group_id(group_id)
		) ENGINE=InnoDB $c"));
	}
	private static function verify_whatsapp_booking_groups_schema():void{
		global $wpdb;$table=$wpdb->prefix.'dzn_whatsapp_booking_groups';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing whatsapp_booking_groups');
		foreach(array('uid','confirmation_id','delivery_id','booking_request_id','subject','state','request_id','group_id','invite_link','attempt_count','next_attempt_at','last_error_code','welcome_state','student_invite_state','teacher_invite_state','admin_alerted_at','created_at','updated_at') as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: whatsapp group '.$column);
		if(!self::has_index($table,'confirmation',true))throw new \RuntimeException('Migration verification failed: whatsapp group confirmation uniqueness');
		if(!self::has_index($table,'dispatch',false))throw new \RuntimeException('Migration verification failed: whatsapp group dispatch index');
	}
	/**
	 * Migration 092: align every LIVE continuation hold frozen on the previous thirty-day or legacy
	 * six-day window with the five-week payment window, so an existing Student payment link stays
	 * payable to the boundary the rule now states. Released and expired holds are history and are
	 * never extended: extending a released hold would re-claim capacity that may already belong to
	 * another Student. Idempotent by construction: a canonical expiry is skipped, and the update is
	 * keyed to the exact old value so a concurrent release or expiry is never overwritten.
	 */
	private static function install_canonical_continuation_five_week_window():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $now=gmdate('Y-m-d H:i:s');
		$rows=(array)$wpdb->get_results($wpdb->prepare("SELECT r.id,r.continuation_case_id,r.starts_at_utc,r.expires_at,c.intro_ends_at_utc FROM {$p}canonical_continuation_reservations r INNER JOIN {$p}canonical_continuation_cases c ON c.id=r.continuation_case_id WHERE r.state='active' AND r.expires_at>%s ORDER BY r.id",$now));
		foreach($rows as $row){
			$caseId=(int)$row->continuation_case_id;
			$current=(string)$row->expires_at;
			$canonical=gmdate('Y-m-d H:i:s',strtotime((string)$row->intro_ends_at_utc.' UTC')+35*86400);
			$previous=gmdate('Y-m-d H:i:s',strtotime((string)$row->intro_ends_at_utc.' UTC')+30*86400);
			$legacyBoundary=gmdate('Y-m-d H:i:s',strtotime((string)$row->intro_ends_at_utc.' UTC')+6*86400);
			$legacy=(string)$row->starts_at_utc<$legacyBoundary?(string)$row->starts_at_utc:$legacyBoundary;
			$reservationChanged=false;
			if($current!==$canonical){
				// An arbitrary expiry was never produced by this rule; leave it alone.
				if($current!==$previous&&$current!==$legacy)continue;
				$updated=$wpdb->query($wpdb->prepare("UPDATE {$p}canonical_continuation_reservations SET expires_at=%s,rule_version=%s,reservation_version=reservation_version+1,updated_at=%s,updated_by=0 WHERE id=%d AND state='active' AND expires_at=%s",$canonical,'canonical_continuation_v1',$now,(int)$row->id,$current));
				if($updated===false)throw new \RuntimeException('Migration operation failed: continuation window upgrade');
				if($updated!==1)continue;
				$reservationChanged=true;
			}
			// A live issued offer carries the reservation's frozen deadline; move it with the hold so
			// the Student's open link stays payable. An already-lapsed offer stays lapsed.
			$offerIds=array();
			foreach((array)$wpdb->get_results($wpdb->prepare("SELECT id FROM {$p}commercial_offers WHERE continuation_case_id=%d AND state='issued' AND expires_at IN (%s,%s) AND expires_at>%s ORDER BY id",$caseId,$previous,$legacy,$now)) as $offer)$offerIds[]=(int)$offer->id;
			if($offerIds!==array()){
				$placeholders=implode(',',array_fill(0,count($offerIds),'%d'));
				$updatedOffers=$wpdb->query($wpdb->prepare("UPDATE {$p}commercial_offers SET expires_at=%s,offer_version=offer_version+1,updated_at=%s,updated_by=0 WHERE id IN ({$placeholders}) AND state='issued' AND expires_at IN (%s,%s)",array_merge(array($canonical,$now),$offerIds,array($previous,$legacy))));
				if($updatedOffers===false)throw new \RuntimeException('Migration operation failed: continuation offer window upgrade');
			}
			$extended=$reservationChanged||$offerIds!==array();
			if($extended||$current===$canonical)self::audit_canonical_continuation_window((int)$row->id,$caseId,$current,$canonical,$offerIds,$now,$extended);
		}
	}
	/**
	 * One digest-keyed record per extended hold, and one verification record for an already-canonical
	 * hold that has no extension evidence. The second form recovers a hold whose earlier audit insert
	 * failed after its reservation deadline had already been committed; a repeat duplicates neither.
	 */
	private static function audit_canonical_continuation_window(int $reservationId,int $caseId,string $from,string $to,array $offerIds,string $occurredAt,bool $extended):void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$key=hash('sha256','canonical_continuation_five_week_window:'.$reservationId);
		$verifiedKey=hash('sha256','canonical_continuation_five_week_window_verified:'.$reservationId);
		if($wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}platform_audit_events WHERE idempotency_key IN (%s,%s)",$key,$verifiedKey))!==null)return;
		$detail='reservation='.$reservationId.';case='.$caseId.';from='.$from.';to='.$to.';offers='.($offerIds===array()?'none':implode(',',$offerIds));
		if(!$extended)$detail.=';evidence=canonical_window_verified';
		// aggregate_type is varchar(32): a table name such as canonical_continuation_reservations is too long.
		$wpdb->insert($p.'platform_audit_events',array(
			'aggregate_type'=>'continuation_reservation','aggregate_id'=>$reservationId,
			'event_type'=>$extended?'canonical_continuation.reservation_extended':'canonical_continuation.reservation_window_verified',
			'actor_type'=>'system','actor_id'=>null,'reason_code'=>'five_week_payment_window','safe_detail'=>substr($detail,0,190),
			'idempotency_key'=>$extended?$key:$verifiedKey,'occurred_at'=>$occurredAt,
		));
		if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: continuation window audit');
	}
	/** No live hold or issued offer may still carry a window the rule has retired. */
	private static function verify_canonical_continuation_five_week_window():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $now=gmdate('Y-m-d H:i:s');
		$legacyHolds=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_continuation_reservations r INNER JOIN {$p}canonical_continuation_cases c ON c.id=r.continuation_case_id WHERE r.state='active' AND r.expires_at>%s AND (r.expires_at=DATE_ADD(c.intro_ends_at_utc,INTERVAL 30 DAY) OR r.expires_at=LEAST(DATE_ADD(c.intro_ends_at_utc,INTERVAL 6 DAY),r.starts_at_utc))",$now));
		if($legacyHolds!==0)throw new \RuntimeException('Migration verification failed: legacy continuation window remains');
		$legacyOffers=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_offers o INNER JOIN {$p}canonical_continuation_cases c ON c.id=o.continuation_case_id INNER JOIN {$p}canonical_continuation_reservations r ON r.continuation_case_id=o.continuation_case_id AND r.state='active' AND r.expires_at>%s WHERE o.state='issued' AND o.expires_at>%s AND (o.expires_at=DATE_ADD(c.intro_ends_at_utc,INTERVAL 30 DAY) OR o.expires_at=LEAST(DATE_ADD(c.intro_ends_at_utc,INTERVAL 6 DAY),r.starts_at_utc))",$now,$now));
		if($legacyOffers!==0)throw new \RuntimeException('Migration verification failed: legacy continuation offer window remains');
	}
	/** A version option is never proof that the concurrency-critical schema exists. */
	private static function verify_current_schema(): void {
		$required = array( '001_initial_core_schema', '002_principal_invitation_foundation', '003_invitation_recipient_snapshot', '004_teaching_eligibility_foundation', '005_teacher_availability_foundation', '006_booking_request_core', '007_booking_request_intake_privacy', '008_coordination_candidate_foundation', '009_teacher_availability_assent', '010_proposal_foundation', '011_provisional_acceptance_evidence', '012_student_identity_acceptance_authority', '013_final_acceptance_arrangement_foundation', '014_canonical_enrolment_foundation', '015_enrolment_conversion_authority', '016_teacher_assignment_foundation', '017_canonical_term_foundation', '018_canonical_term_authority', '019_canonical_enrolment_lifecycle_authority', '020_canonical_lesson_authority', '021_canonical_lesson_schedule_authority', '022_canonical_lesson_delivery_attendance_authority', '023_canonical_attendance_intake_authority', '024_post_intro_continuation_slot_reservation_authority', '025_commercial_purchase_funding_authority', '026_renewal_recurring_enrolment_authority', '027_google_calendar_meet_provider_integration', '028_payment_execution_seam_provider_adapter', '029_payment_event_decision_claim_authority', '030_finance_payability_rate_statement_authority', '031_portal_facing_services_principal_authorization', '032_notification_communications_authority', '033_core_dataset_technical_prerequisites', '034_teacher_onboarding_lifecycle', '035_provider_reference_vault', '036_checkout_session_authority', '037_student_account_claim_invitation_authority', '038_operational_cashbook_authority', '039_payment_secret_cipher_version_width', '040_notification_cipher_version_width', '042_booking_teacher_delivery' );
		$required[] = '043_booking_teacher_response';
		$required[] = '044_booking_notification_recovery';
		$required[] = '045_renewal_cycle_automatic_charge_at';
		$required[] = '046_google_oauth_openid_subject';
		$required[] = '047_stripe_canonical_account_reference';
		$required[] = '048_post_intro_enrolment_automation';
		$required[] = '049_finance_administration';
		$required[] = '050_intro_payment_authority';
		$required[] = '051_teacher_rate_origin';
		$required[] = '052_payment_plan_choice';
		$required[] = '054_lesson_reschedule_authority';
		$required[] = '055_recording_decision_authority';
		$required[] = '056_notification_management';
		$required[] = '057_telnyx_provider_events';
		$required[] = '058_golden_hour_pay_snapshot_details';
		$required[] = '059_golden_hour_iran_global';
		$required[] = '060_manual_refund_reservations';
		$required[] = '061_statement_email_outbox';
		$required[] = '062_statement_batch_runs';
		$required[] = '063_finance_notification_outbox';
		$required[] = '064_teacher_induction_progress';

		$required[] = '065_confirmed_intro_cancellation';
		$required[] = '066_consent_lifecycle_authority';
		$required[] = '067_recording_archive_authority';
		$required[] = '068_google_meet_classroom_authority';
		$required[] = '069_booking_allocation';
		$required[] = '070_stripe_live_mode';
		$required[] = '071_post_intro_feedback';
		$required[] = '072_intro_recurring_slot_override';
		$required[] = '073_teacher_lesson_notes';
		$required[] = '074_god_mode_super_tester';
		$required[] = '075_teacher_booking_declines';
		$required[] = '076_instrument_aware_availability';
		$required[] = '077_notification_manual_send';
		$required[] = '078_people_directory_contacts';
		$required[] = '079_telnyx_template_text';
		$required[] = '080_intro_payment_expiry';
		$required[] = '081_teacher_booking_priorities';
		$required[] = '082_booking_reoffer_lift';
		$required[] = '083_telnyx_receipt_evidence';
		$required[] = '084_telnyx_correlation_scope';
		$required[] = '085_teacher_statement_disbursements';
		$required[] = '086_intro_payment_reconciliation';
		$required[] = '087_finance_exception_dedupe';
		$required[] = '088_golden_hour_window_definition_repair';
		$required[] = '089_test_mode_settlement_marker';
		$required[] = '090_finance_cashbook_automation';
		$required[] = '091_whatsapp_booking_groups';
		$required[] = '092_canonical_continuation_five_week_window';
		$required[] = '093_teacher_principal_role_backfill';
		$required[] = '094_direct_term_renewal_authority';
		$required[] = '095_direct_enrolment_authority';
		$required[] = '096_direct_term_activation';
		$required[] = '097_meet_conference_occurrence_binding';
		$required[] = '098_post_intro_slot_conflict';
		$required[] = '099_booking_waiting_list';
		$required[] = '099_post_intro_recovery_diagnostics';
		$required[] = '100_portal_notification_buttons';
		$required[] = '101_configuration_centre';
		$required[] = '102_meet_recording_retention';
		$required[] = '103_notification_rule_engine';
		$required[] = '104_canonical_attendance_correction_authority';
		$required[] = '105_remuneration_agreements';
		$required[] = '106_statement_lifecycle_authority';

		$completed = (array) get_option( self::COMPLETED, array() );
		foreach ( $required as $migration ) if ( ! in_array( $migration, $completed, true ) ) throw new \RuntimeException( 'Migration verification failed: completed migration ' . $migration );
		self::verify_portal_notification_buttons();
		self::verify_schema(); self::verify_instrument_aware_availability(); self::verify_principal_invitation_schema(); self::verify_delivery_preparation_schema(); self::verify_teaching_eligibility_schema(); self::verify_teacher_availability_schema(); self::verify_booking_request_schema(); self::verify_booking_request_intake_privacy_schema(); self::verify_coordination_candidate_schema(); self::verify_teacher_availability_assent_schema(); self::verify_proposal_schema(); self::verify_provisional_acceptance_schema(); self::verify_student_identity_acceptance_authority_schema(); self::verify_final_acceptance_arrangement_schema(); self::verify_canonical_enrolment_schema(); self::verify_enrolment_conversion_schema(); self::verify_teacher_assignment_schema(); self::verify_canonical_term_schema(); self::verify_canonical_term_authority_schema(); self::verify_canonical_enrolment_lifecycle_authority_schema(); self::verify_canonical_lesson_authority_schema(); self::verify_canonical_lesson_schedule_authority_schema(); self::verify_canonical_lesson_delivery_authority_schema(); self::verify_canonical_attendance_intake_schema(); self::verify_canonical_continuation_schema(); self::verify_commercial_purchase_schema(); self::verify_renewal_recurring_enrolment_schema(); self::verify_google_calendar_meet_provider_integration_schema(); self::verify_payment_execution_schema(); self::verify_payment_event_decision_claim_schema(); self::verify_finance_payability_rate_statement_schema(); self::verify_portal_facing_services_schema(); self::verify_notification_communications_schema(); self::verify_notification_manual_send_schema(); self::verify_core_dataset_technical_prerequisites_schema(); self::verify_teacher_onboarding_lifecycle_schema(); self::verify_provider_reference_vault_schema(); self::verify_checkout_session_authority_schema(); self::verify_student_account_claim_invitation_schema(); self::verify_operational_cashbook_schema(); self::verify_finance_administration_schema(); self::verify_intro_payment_authority_schema(); self::verify_teacher_rate_origin_schema(); self::verify_payment_secret_cipher_version_width(); self::verify_notification_cipher_version_width(); self::verify_teacher_principal_projection(); self::verify_booking_teacher_delivery_schema(); self::verify_booking_teacher_response_schema(); self::verify_google_oauth_scope_policy(); self::verify_stripe_canonical_account_reference(); self::verify_post_intro_enrolment_automation_schema(); self::verify_payment_plan_choice_schema(); self::verify_lesson_reschedule_authority_schema(); self::verify_notification_management_schema(); self::verify_telnyx_provider_events_schema(); self::verify_telnyx_template_text_schema(); self::verify_golden_hour_pay_snapshot_details_schema(); self::verify_golden_hour_iran_global_schema();self::verify_test_mode_settlement_marker_schema();self::verify_manual_refund_reservations_schema(); self::verify_statement_email_outbox_schema(); self::verify_statement_batch_runs_schema(); self::verify_finance_notification_outbox_schema(); self::verify_teacher_induction_progress_schema(); self::verify_consent_lifecycle_authority_schema(); self::verify_recording_archive_authority_schema(); self::verify_google_meet_classroom_authority_schema(); self::verify_stripe_live_mode_schema(); self::verify_post_intro_feedback_schema(); self::verify_intro_recurring_slot_override_schema(); self::verify_teacher_lesson_notes_schema(); self::verify_god_mode_super_tester_schema(); self::verify_teacher_booking_declines_schema();self::verify_people_directory_contacts_schema();self::verify_intro_payment_expiry_schema();self::verify_teacher_booking_priorities_schema();self::verify_booking_reoffer_lift_schema();self::verify_telnyx_receipt_evidence_schema();self::verify_telnyx_correlation_scope_schema();self::verify_teacher_statement_disbursements_schema();self::verify_intro_payment_reconciliation_schema();self::verify_finance_exception_dedupe_schema();self::verify_finance_cashbook_automation_schema();self::verify_whatsapp_booking_groups_schema();self::verify_booking_allocation_schema();self::verify_confirmed_intro_cancellation_schema();self::verify_recording_decision_authority_schema();self::verify_direct_term_renewal_authority_schema();self::verify_direct_enrolment_authority_schema();self::verify_direct_term_activation_schema();self::verify_meet_conference_occurrence_binding();self::verify_post_intro_slot_conflict();self::verify_teacher_principal_role_backfill();self::verify_canonical_continuation_five_week_window();self::verify_booking_waiting_list_schema();self::verify_post_intro_recovery_diagnostics();self::verify_configuration_centre_schema();self::verify_meet_recording_retention_schema();self::verify_notification_rule_engine();self::verify_canonical_attendance_correction_authority_schema();self::verify_remuneration_agreements_schema();self::verify_statement_lifecycle_authority_schema();	}
	private static function verify_portal_notification_buttons(): void {
		global $wpdb;
		$table=$wpdb->prefix.'dzn_portal_notifications';
		$column=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'button_parts'");
		if(!$column || strtolower($column->Type)!=='mediumtext' || $column->Null!=='YES'){
			throw new \RuntimeException('Migration verification failed: portal_notifications.button_parts');
		}
	}
	private static function install_configuration_centre(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}configuration_values (config_key varchar(191) NOT NULL,value_json longtext NOT NULL,version bigint unsigned NOT NULL,updated_at_utc datetime NOT NULL,updated_by bigint unsigned NOT NULL,batch_id varchar(64) NOT NULL,PRIMARY KEY  (config_key),KEY batch_id (batch_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}configuration_versions (id bigint unsigned NOT NULL AUTO_INCREMENT,config_key varchar(191) NOT NULL,version bigint unsigned NOT NULL,previous_json longtext NULL,new_json longtext NOT NULL,batch_id varchar(64) NOT NULL,reason varchar(500) NOT NULL DEFAULT '',status varchar(24) NOT NULL DEFAULT 'published',effective_at_utc datetime NOT NULL,modified_at_utc datetime NOT NULL,published_at_utc datetime NOT NULL,actor_id bigint unsigned NOT NULL,idempotency_key varchar(191) NULL,PRIMARY KEY  (id),UNIQUE KEY config_version (config_key,version),KEY batch_id (batch_id),KEY actor_id (actor_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}configuration_drafts (id varchar(64) NOT NULL,owner_id bigint unsigned NOT NULL,base_versions_json longtext NOT NULL,changes_json longtext NOT NULL,reason varchar(500) NOT NULL DEFAULT '',status varchar(24) NOT NULL DEFAULT 'draft',created_at_utc datetime NOT NULL,updated_at_utc datetime NOT NULL,PRIMARY KEY  (id),KEY owner_status (owner_id,status)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}configuration_commands (idempotency_key char(64) NOT NULL,operation varchar(32) NOT NULL,actor_id bigint unsigned NOT NULL,result_json longtext NOT NULL,created_at_utc datetime NOT NULL,batch_id varchar(64) NULL,PRIMARY KEY  (idempotency_key),KEY actor_id (actor_id)) ENGINE=InnoDB $c",
		);
		foreach($tables as $sql) dbDelta(self::dbdelta_sql($sql));
		if($wpdb->last_error!=='') throw new \RuntimeException('Migration operation failed: configuration centre');
	}
	private static function verify_configuration_centre_schema(): void {
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$spec=array('configuration_values'=>array('config_key','value_json','version','updated_at_utc','updated_by','batch_id'),'configuration_versions'=>array('id','config_key','version','previous_json','new_json','batch_id','reason','status','effective_at_utc','modified_at_utc','published_at_utc','actor_id','idempotency_key'),'configuration_drafts'=>array('id','owner_id','base_versions_json','changes_json','reason','status','created_at_utc','updated_at_utc'),'configuration_commands'=>array('idempotency_key','operation','actor_id','result_json','created_at_utc','batch_id'));
		foreach($spec as $table=>$columns){
			$full=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$full))!==$full) throw new \RuntimeException('Migration verification failed: missing '.$table);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$full)),'InnoDB')!==0) throw new \RuntimeException('Migration verification failed: '.$table.' must use InnoDB');
			foreach($columns as $column) if(!$wpdb->get_row("SHOW COLUMNS FROM {$full} LIKE '{$column}'")) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
		}
		if(!self::has_index_columns($p.'configuration_versions','config_version',true,array('config_key','version'))) throw new \RuntimeException('Migration verification failed: configuration_versions.config_version');
		foreach(array(array('configuration_values','batch_id',false,array('batch_id')),array('configuration_versions','batch_id',false,array('batch_id')),array('configuration_drafts','owner_status',false,array('owner_id','status')),array('configuration_commands','actor_id',false,array('actor_id'))) as $index){ if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3])) throw new \RuntimeException('Migration verification failed: configuration index '.$index[0].'.'.$index[1]); }
	}
	/**
	 * Admin-configurable notification rule engine (Schema 66 / migration 102).
	 *
	 * The rule engine owns its delivery aggregate in six new tables and reuses the shared transport
	 * composition for actual dispatch. No foreign keys and no CHECK constraints: JSON documents live
	 * in LONGTEXT columns (MariaDB's JSON type carries a CHECK constraint the verification rejects).
	 */
	private static function install_notification_rule_engine():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}notification_rule_definitions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,event_key varchar(191) NOT NULL,name varchar(191) NOT NULL,category varchar(32) NOT NULL,state varchar(16) NOT NULL,active_version_id bigint unsigned NULL,rule_version int unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,created_by bigint unsigned NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY event_key(event_key),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_rule_versions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,rule_id bigint unsigned NOT NULL,version_number int unsigned NOT NULL,condition_tree longtext NULL,recipient_config longtext NULL,channel_config longtext NULL,schedule_config longtext NULL,copy_overrides longtext NULL,retry_policy longtext NULL,state varchar(16) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY rule_version(rule_id,version_number),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_rule_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,event_key varchar(191) NOT NULL,subject_kind varchar(32) NOT NULL,subject_id bigint unsigned NOT NULL,payload longtext NULL,idempotency_key char(64) NOT NULL,state varchar(16) NOT NULL,observed_at datetime NOT NULL,processed_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY idempotency_key(idempotency_key),KEY state(state),KEY event_key(event_key),KEY subject(subject_kind,subject_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_rule_deliveries (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,rule_id bigint unsigned NOT NULL,version_id bigint unsigned NOT NULL,event_id bigint unsigned NOT NULL,event_key varchar(191) NOT NULL,recipient_kind varchar(16) NOT NULL,recipient_id bigint unsigned NOT NULL,recipient_digest char(64) NOT NULL,contact_digest char(64) NOT NULL,contact_envelope mediumblob NULL,contact_cipher_version varchar(32) NULL,contact_expires_at datetime NULL,locale varchar(16) NOT NULL,timezone varchar(64) NOT NULL,channels longtext NOT NULL,scheduled_for datetime NOT NULL,state varchar(16) NOT NULL,observed_at datetime NOT NULL,schedule_anchor_at datetime NULL,expires_at datetime NULL,facts_snapshot longtext NULL,idempotency_key char(64) NOT NULL,attempt_count int unsigned NOT NULL DEFAULT 0,next_attempt_at datetime NULL,last_error_code varchar(64) NULL,delivery_version int unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY idempotency_key(idempotency_key),KEY dispatch(state,scheduled_for),KEY recipient(recipient_kind,recipient_id),KEY event_key(event_key),KEY rule_id(rule_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_rule_attempts (id bigint unsigned NOT NULL AUTO_INCREMENT,delivery_id bigint unsigned NOT NULL,attempt_sequence int unsigned NOT NULL,channel varchar(16) NOT NULL,state varchar(16) NOT NULL,outcome_code varchar(64) NULL,attempted_at datetime NOT NULL,finished_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY delivery_sequence(delivery_id,attempt_sequence,channel),KEY delivery_id(delivery_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_rule_logs (id bigint unsigned NOT NULL AUTO_INCREMENT,delivery_id bigint unsigned NULL,event_key varchar(191) NULL,rule_id bigint unsigned NULL,level varchar(16) NOT NULL,code varchar(64) NOT NULL,detail text NULL,created_at datetime NOT NULL,PRIMARY KEY(id),KEY delivery_id(delivery_id),KEY event_key(event_key),KEY created_at(created_at)) ENGINE=InnoDB $c"
		);
		foreach($tables as $sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: notification rule engine');}
	}
	private static function verify_notification_rule_engine():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$tables=array(
			'notification_rule_definitions'=>array('uid','reference_code','event_key','name','category','state','active_version_id','rule_version','created_at','created_by','updated_at','updated_by'),
			'notification_rule_versions'=>array('uid','rule_id','version_number','condition_tree','recipient_config','channel_config','schedule_config','copy_overrides','retry_policy','state','created_at','created_by'),
			'notification_rule_events'=>array('uid','event_key','subject_kind','subject_id','payload','idempotency_key','state','observed_at','processed_at','created_at','updated_at'),
			'notification_rule_deliveries'=>array('uid','rule_id','version_id','event_id','event_key','recipient_kind','recipient_id','recipient_digest','contact_digest','contact_envelope','contact_cipher_version','contact_expires_at','locale','timezone','channels','scheduled_for','state','observed_at','schedule_anchor_at','expires_at','facts_snapshot','idempotency_key','attempt_count','next_attempt_at','last_error_code','delivery_version','created_at','updated_at'),
			'notification_rule_attempts'=>array('delivery_id','attempt_sequence','channel','state','outcome_code','attempted_at','finished_at','created_at','updated_at'),
			'notification_rule_logs'=>array('delivery_id','event_key','rule_id','level','code','detail','created_at')
		);
		foreach($tables as $table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: '.$table.' must use InnoDB');foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}
		foreach(array(array('notification_rule_definitions','reference_code',true,array('reference_code')),array('notification_rule_versions','rule_version',true,array('rule_id','version_number')),array('notification_rule_events','idempotency_key',true,array('idempotency_key')),array('notification_rule_deliveries','idempotency_key',true,array('idempotency_key')),array('notification_rule_deliveries','dispatch',false,array('state','scheduled_for')),array('notification_rule_deliveries','recipient',false,array('recipient_kind','recipient_id')),array('notification_rule_attempts','delivery_sequence',true,array('delivery_id','attempt_sequence','channel')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: rule engine index '.$index[0].'.'.$index[1]);
	}

	private static function install(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
		"CREATE TABLE {$p}teachers (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,status varchar(32) NOT NULL,persian_name varchar(191) NULL,english_name varchar(191) NULL,display_name varchar(191) NOT NULL,email varchar(254) NULL,phone varchar(32) NULL,whatsapp_phone varchar(32) NULL,country_code char(2) NULL,city varchar(191) NULL,timezone varchar(64) NULL,timezone_source varchar(32) NULL,locale varchar(16) NULL,calendar_preference varchar(16) NULL,wordpress_user_id bigint unsigned NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY (id),UNIQUE KEY uid (uid),UNIQUE KEY reference_code (reference_code),KEY status (status),KEY email (email),KEY wordpress_user_id (wordpress_user_id),KEY archived_at (archived_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}students (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,status varchar(32) NOT NULL,first_name varchar(191) NULL,last_name varchar(191) NULL,display_name varchar(191) NOT NULL,email varchar(254) NULL,phone varchar(32) NULL,whatsapp_phone varchar(32) NULL,country_code char(2) NULL,city varchar(191) NULL,timezone varchar(64) NULL,timezone_source varchar(32) NULL,locale varchar(16) NULL,calendar_preference varchar(16) NULL,wordpress_user_id bigint unsigned NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY status(status),KEY email(email),KEY wordpress_user_id(wordpress_user_id),KEY archived_at(archived_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}instruments (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,slug varchar(191) NOT NULL,name_fa varchar(191) NULL,name_en varchar(191) NULL,status varchar(32) NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY slug(slug),KEY status(status),KEY archived_at(archived_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}courses (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,instrument_id bigint unsigned NOT NULL,name_fa varchar(191) NOT NULL,name_en varchar(191) NOT NULL,course_type varchar(32) NOT NULL,status varchar(32) NOT NULL,default_duration_minutes smallint unsigned NOT NULL,default_buffer_minutes smallint unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY instrument_id(instrument_id),KEY status(status),KEY course_type(course_type),KEY archived_at(archived_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}enrolments (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,status varchar(32) NOT NULL,started_at datetime NULL,ended_at datetime NULL,preferred_weekday tinyint unsigned NULL,preferred_local_time time NULL,schedule_timezone varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY student_id(student_id),KEY teacher_id(teacher_id),KEY course_id(course_id),KEY status(status),KEY schedule_timezone(schedule_timezone),KEY archived_at(archived_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}terms (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,enrolment_id bigint unsigned NOT NULL,sequence_number smallint unsigned NOT NULL,status varchar(32) NOT NULL,lesson_allocation smallint unsigned NOT NULL,replacement_allowance smallint unsigned NOT NULL,starts_at datetime NULL,ends_at datetime NULL,activated_at datetime NULL,completed_at datetime NULL,payment_state varchar(32) NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY enrolment_sequence(enrolment_id,sequence_number),KEY enrolment_id(enrolment_id),KEY status(status),KEY payment_state(payment_state),KEY archived_at(archived_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}lessons (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NULL,term_id bigint unsigned NULL,lesson_type varchar(32) NOT NULL,status varchar(32) NOT NULL,sequence_number smallint unsigned NULL,current_schedule_version_id bigint unsigned NULL,replacement_for_lesson_id bigint unsigned NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,cancelled_at datetime NULL,completed_at datetime NULL,archived_at datetime NULL,archived_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY student_id(student_id),KEY teacher_id(teacher_id),KEY course_id(course_id),KEY enrolment_id(enrolment_id),KEY term_id(term_id),KEY status(status),KEY lesson_type(lesson_type),KEY current_schedule_version_id(current_schedule_version_id),KEY replacement_for_lesson_id(replacement_for_lesson_id),KEY archived_at(archived_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}lesson_schedule_versions (id bigint unsigned NOT NULL AUTO_INCREMENT,lesson_id bigint unsigned NOT NULL,version_number smallint unsigned NOT NULL,starts_at_utc datetime NOT NULL,ends_at_utc datetime NOT NULL,schedule_timezone varchar(64) NOT NULL,local_wall_date date NOT NULL,local_wall_time time NOT NULL,reason varchar(255) NULL,changed_by bigint unsigned NULL,created_at datetime NOT NULL,superseded_at datetime NULL,PRIMARY KEY(id),UNIQUE KEY lesson_version(lesson_id,version_number),KEY starts_at_utc(starts_at_utc),KEY ends_at_utc(ends_at_utc),KEY lesson_current(lesson_id,superseded_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}operational_exceptions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,exception_type varchar(64) NOT NULL,severity varchar(16) NOT NULL,entity_type varchar(32) NULL,entity_id bigint unsigned NULL,fingerprint char(64) NOT NULL,status varchar(32) NOT NULL,summary varchar(255) NOT NULL,safe_detail text NULL,error_code varchar(64) NULL,detected_at datetime NOT NULL,last_seen_at datetime NOT NULL,resolved_at datetime NULL,resolved_by bigint unsigned NULL,resolution_note text NULL,retry_available tinyint(1) NOT NULL DEFAULT 0,retry_count smallint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY status(status),KEY severity(severity),KEY exception_type(exception_type),KEY fingerprint(fingerprint),KEY entity(entity_type,entity_id),KEY detected_at(detected_at),KEY last_seen_at(last_seen_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}teacher_profile_links (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,profile_source varchar(32) NOT NULL,profile_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,removed_at datetime NULL,removed_by bigint unsigned NULL,PRIMARY KEY(id),KEY teacher_id(teacher_id),KEY profile(profile_source,profile_id),KEY removed_at(removed_at)) ENGINE=InnoDB $c"
		); foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); }
	}
	private static function verify_schema():void { global $wpdb; $p=$wpdb->prefix.'dzn_'; $tables=array('teachers','students','instruments','courses','enrolments','terms','lessons','lesson_schedule_versions','operational_exceptions','teacher_profile_links'); foreach($tables as $table){ if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$p.$table))!==$p.$table) throw new \RuntimeException('Migration verification failed: missing '.$table); } foreach(array('teachers','students','instruments','courses','enrolments','terms','lessons') as $table){ $column=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE 'reference_code'"); if(!$column||$column->Null!=='YES'||!self::has_index($p.$table,'reference_code',true)||!self::has_index($p.$table,'uid',true)) throw new \RuntimeException('Migration verification failed: identity contract'); } foreach(array(array('instruments','slug',true),array('terms','enrolment_sequence',true),array('lesson_schedule_versions','lesson_version',true),array('enrolments','schedule_timezone',false),array('terms','enrolment_id',false),array('terms','payment_state',false),array('lessons','current_schedule_version_id',false),array('lessons','replacement_for_lesson_id',false),array('operational_exceptions','fingerprint',false),array('operational_exceptions','entity',false)) as $spec){if(!self::has_index($p.$spec[0],$spec[1],$spec[2]))throw new \RuntimeException('Migration verification failed: index '.$spec[1]);} foreach(array('exception_type'=>'varchar(64)','severity'=>'varchar(16)','fingerprint'=>'char(64)','error_code'=>'varchar(64)') as $column=>$type){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}operational_exceptions LIKE '{$column}'");if(!$row||strtolower($row->Type)!==$type)throw new \RuntimeException('Migration verification failed: exception column '.$column);} }
	private static function install_principal_invitation_foundation(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
		"CREATE TABLE {$p}teacher_onboarding_states (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,state varchar(32) NOT NULL,readiness_state varchar(32) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY teacher_id(teacher_id),KEY state(state)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}teacher_principal_links (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,wordpress_user_id bigint unsigned NOT NULL,status varchar(16) NOT NULL,linked_at datetime NOT NULL,linked_by bigint unsigned NULL,revoked_at datetime NULL,revoked_by bigint unsigned NULL,reason_code varchar(64) NULL,PRIMARY KEY(id),UNIQUE KEY teacher_id(teacher_id),UNIQUE KEY wordpress_user_id(wordpress_user_id),KEY status(status)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}student_principal_links (id bigint unsigned NOT NULL AUTO_INCREMENT,student_id bigint unsigned NOT NULL,wordpress_user_id bigint unsigned NOT NULL,status varchar(16) NOT NULL,linked_at datetime NOT NULL,linked_by bigint unsigned NULL,revoked_at datetime NULL,revoked_by bigint unsigned NULL,reason_code varchar(64) NULL,PRIMARY KEY(id),UNIQUE KEY student_id(student_id),UNIQUE KEY wordpress_user_id(wordpress_user_id),KEY status(status)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}teacher_invitations (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,recipient_digest char(64) NOT NULL,current_generation_number int unsigned NOT NULL DEFAULT 0,status varchar(24) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY teacher_id(teacher_id),KEY status(status)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}teacher_invitation_generations (id bigint unsigned NOT NULL AUTO_INCREMENT,invitation_id bigint unsigned NOT NULL,generation_number int unsigned NOT NULL,recipient_snapshot varchar(320) NULL,recipient_digest char(64) NULL,secret_digest char(64) NULL,status varchar(24) NOT NULL,expires_at datetime NOT NULL,delivery_prepared_at datetime NULL,delivery_attempt_count smallint unsigned NOT NULL DEFAULT 0,claimed_at datetime NULL,revoked_at datetime NULL,superseded_at datetime NULL,delivery_key char(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY invitation_generation(invitation_id,generation_number),UNIQUE KEY secret_digest(secret_digest),UNIQUE KEY delivery_key(delivery_key),KEY status_expires(status,expires_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}student_account_invitations (id bigint unsigned NOT NULL AUTO_INCREMENT,student_id bigint unsigned NOT NULL,recipient_digest char(64) NOT NULL,current_generation_number int unsigned NOT NULL DEFAULT 0,status varchar(24) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY student_id(student_id),KEY status(status)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}student_account_invitation_generations (id bigint unsigned NOT NULL AUTO_INCREMENT,invitation_id bigint unsigned NOT NULL,generation_number int unsigned NOT NULL,secret_digest char(64) NOT NULL,status varchar(24) NOT NULL,expires_at datetime NOT NULL,claimed_at datetime NULL,revoked_at datetime NULL,superseded_at datetime NULL,delivery_key char(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY invitation_generation(invitation_id,generation_number),UNIQUE KEY secret_digest(secret_digest),UNIQUE KEY delivery_key(delivery_key),KEY status_expires(status,expires_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}account_claim_attempts (id bigint unsigned NOT NULL AUTO_INCREMENT,invitation_id bigint unsigned NOT NULL,generation_id bigint unsigned NOT NULL,domain varchar(16) NOT NULL,command_key char(64) NOT NULL,wordpress_user_id bigint unsigned NULL,state varchar(40) NOT NULL,provisioning_marker char(64) NULL,recovery_reason varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,finalized_at datetime NULL,PRIMARY KEY(id),UNIQUE KEY command_key(command_key),UNIQUE KEY generation_owner(generation_id),KEY state(state),KEY recovery(state,updated_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}platform_audit_events (id bigint unsigned NOT NULL AUTO_INCREMENT,aggregate_type varchar(32) NOT NULL,aggregate_id bigint unsigned NOT NULL,event_type varchar(64) NOT NULL,actor_type varchar(16) NOT NULL,actor_id bigint unsigned NULL,reason_code varchar(64) NULL,safe_detail text NULL,idempotency_key char(64) NOT NULL,occurred_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY idempotency_key(idempotency_key),KEY aggregate(aggregate_type,aggregate_id),KEY event_type(event_type),KEY occurred_at(occurred_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}platform_outbox (id bigint unsigned NOT NULL AUTO_INCREMENT,aggregate_type varchar(32) NOT NULL,aggregate_id bigint unsigned NOT NULL,event_type varchar(64) NOT NULL,invitation_id bigint unsigned NULL,generation_id bigint unsigned NULL,idempotency_key char(64) NOT NULL,status varchar(16) NOT NULL,available_at datetime NOT NULL,leased_at datetime NULL,processed_at datetime NULL,attempt_count smallint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY idempotency_key(idempotency_key),KEY available(status,available_at),KEY invitation_generation(invitation_id,generation_id)) ENGINE=InnoDB $c"
		); foreach($tables as $sql){dbDelta($sql); if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: '.$wpdb->last_error);}
	}
	/**
	 * Adds the immutable Core-owned recipient binding for databases that completed
	 * 002 before these fields were introduced. dbDelta() did not reliably add
	 * these nullable fields to that existing table, so this is deliberately
	 * introspection-driven and only alters columns that are genuinely absent.
	 */
	private static function install_invitation_recipient_snapshot(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'dzn_teacher_invitation_generations';
		$columns = array(
			'recipient_snapshot' => 'recipient_snapshot varchar(320) NULL',
			'recipient_digest' => 'recipient_digest char(64) NULL',
		);

		foreach ( $columns as $name => $definition ) {
			$column = $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $name ) );
			if ( $column ) {
				continue;
			}
			$result = $wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$definition}" );
			if ( $result === false ) {
				throw new \RuntimeException( 'Migration operation failed: ' . $wpdb->last_error );
			}
		}
	}
	private static function install_teaching_eligibility_foundation(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
		"CREATE TABLE {$p}teacher_course_eligibilities (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,status varchar(16) NOT NULL,effective_from datetime NULL,effective_until datetime NULL,version bigint unsigned NOT NULL DEFAULT 1,reason_code varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY teacher_course(teacher_id,course_id),KEY teacher_status(teacher_id,status),KEY course_status(course_id,status),KEY effective(status,effective_from,effective_until)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}instrument_intro_course_defaults (id bigint unsigned NOT NULL AUTO_INCREMENT,instrument_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,status varchar(16) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,reason_code varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY instrument_id(instrument_id),KEY course_status(course_id,status)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}teacher_accepting_states (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,state varchar(16) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,reason_code varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY teacher_id(teacher_id),KEY state(state)) ENGINE=InnoDB $c"
		); foreach($tables as $sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: '.$wpdb->last_error);}
	}
	private static function install_teacher_availability_foundation(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
		"CREATE TABLE {$p}teacher_availability_profiles (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,timezone varchar(64) NOT NULL,status varchar(16) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,reason_code varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY teacher_id(teacher_id),KEY status(status)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}teacher_availability_rules (id bigint unsigned NOT NULL AUTO_INCREMENT,profile_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,weekday tinyint unsigned NOT NULL,local_start_time time NOT NULL,local_end_time time NOT NULL,state varchar(16) NOT NULL,timezone varchar(64) NOT NULL,status varchar(16) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,reason_code varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY rule_identity(teacher_id,weekday,local_start_time,local_end_time,state,timezone),KEY profile_status(profile_id,status),KEY teacher_weekday(teacher_id,weekday),KEY teacher_status(teacher_id,status)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}teacher_availability_exceptions (id bigint unsigned NOT NULL AUTO_INCREMENT,profile_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,local_date date NOT NULL,all_day tinyint(1) NOT NULL DEFAULT 0,local_start_time time NOT NULL,local_end_time time NOT NULL,state varchar(16) NOT NULL,timezone varchar(64) NOT NULL,status varchar(16) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,reason_code varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY exception_identity(teacher_id,local_date,all_day,local_start_time,local_end_time,state,timezone),KEY profile_status(profile_id,status),KEY teacher_date(teacher_id,local_date),KEY teacher_status(teacher_id,status)) ENGINE=InnoDB $c"
		); foreach($tables as $sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: '.$wpdb->last_error);}
	}
	private static function install_booking_request_core(): void { global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();$tables=array(
	"CREATE TABLE {$p}booking_requests (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,student_id bigint unsigned NULL,requested_instrument_id bigint unsigned NOT NULL,selected_intro_course_id bigint unsigned NULL,lifecycle_status varchar(24) NOT NULL,resolution_state varchar(24) NOT NULL,retention_due_at datetime NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY instrument_status(requested_instrument_id,lifecycle_status),KEY student_id(student_id),KEY retention_due_at(retention_due_at)) ENGINE=InnoDB $c",
	"CREATE TABLE {$p}booking_request_contact_snapshots (id bigint unsigned NOT NULL AUTO_INCREMENT,booking_request_id bigint unsigned NOT NULL,snapshot_sequence smallint unsigned NOT NULL,full_name varchar(191) NOT NULL,email varchar(254) NOT NULL,mobile varchar(32) NOT NULL,country char(2) NOT NULL,city varchar(191) NOT NULL,timezone varchar(64) NOT NULL,communication_language char(2) NOT NULL,whatsapp_same_as_mobile tinyint(1) NOT NULL,whatsapp_number varchar(32) NOT NULL,privacy_notice_version varchar(16) NOT NULL,privacy_notice_accepted tinyint(1) NOT NULL,privacy_notice_accepted_at datetime NOT NULL,submission_source varchar(64) NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY request_snapshot(booking_request_id,snapshot_sequence),KEY email(email),KEY created_at(created_at)) ENGINE=InnoDB $c",
	"CREATE TABLE {$p}booking_request_requested_times (id bigint unsigned NOT NULL AUTO_INCREMENT,booking_request_id bigint unsigned NOT NULL,sequence_number smallint unsigned NOT NULL,local_date date NOT NULL,local_start_time time NOT NULL,timezone varchar(64) NOT NULL,starts_at_utc datetime NOT NULL,instructional_ends_at_utc datetime NOT NULL,occupied_ends_at_utc datetime NOT NULL,instructional_duration_minutes smallint unsigned NOT NULL,buffer_minutes smallint unsigned NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY request_sequence(booking_request_id,sequence_number),UNIQUE KEY request_time_fact(booking_request_id,local_date,local_start_time,timezone,instructional_duration_minutes,buffer_minutes),KEY request_start(booking_request_id,starts_at_utc),KEY occupied_ends_at_utc(occupied_ends_at_utc)) ENGINE=InnoDB $c");foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: '.$wpdb->last_error);}}
	/** Phase 2A.1-D keeps replay, duplicate review and erasure facts non-identifying. */
	private static function install_booking_request_intake_privacy(): void { global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}booking_request_submission_keys (id bigint unsigned NOT NULL AUTO_INCREMENT,key_digest char(64) NOT NULL,payload_digest char(64) NULL,state varchar(16) NOT NULL,booking_request_id bigint unsigned NULL,response_reference varchar(32) NULL,expires_at datetime NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY key_digest(key_digest),KEY request_state(booking_request_id,state),KEY expires_at(expires_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}booking_request_duplicate_flags (id bigint unsigned NOT NULL AUTO_INCREMENT,booking_request_id bigint unsigned NOT NULL,candidate_booking_request_id bigint unsigned NOT NULL,signal_type varchar(16) NOT NULL,signal_digest char(64) NOT NULL,status varchar(32) NOT NULL,review_reason varchar(64) NULL,reviewed_at datetime NULL,reviewed_by bigint unsigned NULL,closed_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,PRIMARY KEY(id),UNIQUE KEY duplicate_signal(booking_request_id,candidate_booking_request_id,signal_type),KEY request_status(booking_request_id,status),KEY candidate_status(candidate_booking_request_id,status)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}booking_request_privacy_tombstones (id bigint unsigned NOT NULL AUTO_INCREMENT,booking_request_id bigint unsigned NOT NULL,erased_at datetime NOT NULL,erased_by bigint unsigned NOT NULL,reason_code varchar(64) NOT NULL,integrity_digest char(64) NOT NULL,PRIMARY KEY(id),UNIQUE KEY booking_request_id(booking_request_id),KEY erased_at(erased_at)) ENGINE=InnoDB $c"
		); foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}
		$contact=$p.'booking_request_contact_snapshots';$request=$p.'booking_requests';
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$contact} LIKE 'email_digest'")){ $sql="ALTER TABLE {$contact} MODIFY full_name varchar(191) NULL, MODIFY email varchar(254) NULL, MODIFY mobile varchar(32) NULL, MODIFY country char(2) NULL, MODIFY city varchar(191) NULL, MODIFY timezone varchar(64) NULL, MODIFY communication_language char(2) NULL, MODIFY whatsapp_same_as_mobile tinyint(1) NULL, MODIFY whatsapp_number varchar(32) NULL, MODIFY privacy_notice_version varchar(16) NULL, MODIFY privacy_notice_accepted tinyint(1) NULL, MODIFY privacy_notice_accepted_at datetime NULL, ADD COLUMN email_digest char(64) NULL, ADD COLUMN mobile_digest char(64) NULL, ADD COLUMN whatsapp_digest char(64) NULL, ADD KEY email_digest(email_digest), ADD KEY mobile_digest(mobile_digest), ADD KEY whatsapp_digest(whatsapp_digest)";if($wpdb->query($sql)===false)throw new \RuntimeException('Migration operation failed');}
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$request} LIKE 'privacy_erased_at'")){ $sql="ALTER TABLE {$request} ADD COLUMN privacy_erased_at datetime NULL, ADD COLUMN privacy_erased_by bigint unsigned NULL, ADD COLUMN privacy_erasure_reason varchar(64) NULL, ADD KEY privacy_erased_at(privacy_erased_at)";if($wpdb->query($sql)===false)throw new \RuntimeException('Migration operation failed');}
		$rows=$wpdb->get_results("SELECT id,email,mobile,whatsapp_number FROM {$contact} WHERE email_digest IS NULL OR mobile_digest IS NULL OR whatsapp_digest IS NULL");foreach($rows as$row){$update=array('email_digest'=>self::private_digest((string)$row->email,'email'),'mobile_digest'=>self::private_digest((string)$row->mobile,'phone'),'whatsapp_digest'=>self::private_digest((string)$row->whatsapp_number,'phone'));if($wpdb->update($contact,$update,array('id'=>(int)$row->id))===false)throw new \RuntimeException('Migration operation failed');}
	}
	/** Phase 2A.2-B: internal coordination context and advisory Teacher considerations only. */
	private static function install_coordination_candidate_foundation(): void { global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}coordination_cases (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,booking_request_id bigint unsigned NOT NULL,state varchar(40) NOT NULL,state_reason_code varchar(64) NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,closed_at datetime NULL,closed_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY booking_request_id(booking_request_id),KEY state(state),KEY updated_at(updated_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}coordination_case_candidates (id bigint unsigned NOT NULL AUTO_INCREMENT,coordination_case_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,source varchar(40) NOT NULL,reason_code varchar(64) NULL,status varchar(40) NOT NULL,status_reason_code varchar(64) NULL,status_at datetime NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY case_teacher(coordination_case_id,teacher_id),KEY case_status(coordination_case_id,status),KEY teacher_status(teacher_id,status),KEY updated_at(updated_at)) ENGINE=InnoDB $c"
		); foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}
	}
	/** Phase 2A.2-C: immutable pre-issue facts and time-bounded Teacher assent. */
	private static function install_teacher_availability_assent(): void { global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}teacher_availability_assent_snapshots (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,booking_request_id bigint unsigned NOT NULL,coordination_case_id bigint unsigned NOT NULL,candidate_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,prospective_subject_ref varchar(64) NOT NULL,course_id bigint unsigned NULL,unresolved_course_spec varchar(128) NULL,delivery_mode varchar(32) NOT NULL,location_scope varchar(64) NOT NULL,frequency_per_week tinyint unsigned NOT NULL,expected_duration_minutes smallint unsigned NOT NULL,schedule_constraints varchar(255) NOT NULL,commencement_window_start datetime NOT NULL,commencement_window_end datetime NOT NULL,timezone varchar(64) NOT NULL,conditions_code varchar(128) NULL,arrangement_fingerprint char(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY candidate_fingerprint(candidate_id,arrangement_fingerprint),KEY request_candidate(booking_request_id,candidate_id),KEY teacher_fingerprint(teacher_id,arrangement_fingerprint),KEY course_id(course_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}teacher_availability_assents (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,snapshot_id bigint unsigned NOT NULL,booking_request_id bigint unsigned NOT NULL,coordination_case_id bigint unsigned NOT NULL,candidate_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,state varchar(24) NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,valid_until datetime NULL,review_by datetime NULL,recorded_at datetime NOT NULL,attribution_type varchar(24) NOT NULL,teacher_actor_user_id bigint unsigned NULL,attested_by bigint unsigned NULL,attribution_basis varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference varchar(128) NOT NULL,evidence_at datetime NOT NULL,uncertainty_code varchar(128) NULL,withdrawn_at datetime NULL,withdrawn_by bigint unsigned NULL,invalidated_at datetime NULL,invalidated_by bigint unsigned NULL,state_reason_code varchar(64) NULL,superseded_by_assent_id bigint unsigned NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY snapshot_current(snapshot_id,state,valid_until,review_by),KEY candidate_current(candidate_id,state,valid_until,review_by),KEY teacher_current(teacher_id,state,valid_until,review_by),KEY request_current(booking_request_id,state),KEY superseded_by(superseded_by_assent_id)) ENGINE=InnoDB $c"
		); foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}
	}
	private static function install_proposal_foundation(): void { global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}proposal_families (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,booking_request_id bigint unsigned NOT NULL,coordination_case_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY booking_request_id(booking_request_id),UNIQUE KEY coordination_case_id(coordination_case_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}proposal_options (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,proposal_family_id bigint unsigned NOT NULL,candidate_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,current_version_id bigint unsigned NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY family_candidate(proposal_family_id,candidate_id),UNIQUE KEY family_teacher(proposal_family_id,teacher_id),UNIQUE KEY current_version_id(current_version_id),KEY teacher_family(teacher_id,proposal_family_id),KEY proposal_family_id(proposal_family_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}proposal_versions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,proposal_family_id bigint unsigned NOT NULL,proposal_option_id bigint unsigned NOT NULL,version_number bigint unsigned NOT NULL,supersedes_proposal_version_id bigint unsigned NULL,booking_request_id bigint unsigned NOT NULL,coordination_case_id bigint unsigned NOT NULL,candidate_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,source_assent_snapshot_id bigint unsigned NOT NULL,source_assent_id bigint unsigned NOT NULL,source_assent_uid char(26) NOT NULL,source_assent_version bigint unsigned NOT NULL,prospective_subject_ref varchar(64) NOT NULL,course_id bigint unsigned NULL,unresolved_course_spec varchar(128) NULL,delivery_mode varchar(32) NOT NULL,location_scope varchar(64) NOT NULL,frequency_per_week tinyint unsigned NOT NULL,expected_duration_minutes smallint unsigned NOT NULL,schedule_constraints varchar(255) NOT NULL,commencement_window_start datetime NOT NULL,commencement_window_end datetime NOT NULL,timezone varchar(64) NOT NULL,conditions_code varchar(128) NULL,arrangement_fingerprint char(64) NOT NULL,assent_valid_until datetime NULL,assent_review_by datetime NULL,assent_recorded_at datetime NOT NULL,assent_attribution_type varchar(24) NOT NULL,assent_authority_actor_id bigint unsigned NOT NULL,assent_attribution_basis varchar(64) NOT NULL,assent_evidence_channel varchar(32) NOT NULL,assent_evidence_reference varchar(128) NOT NULL,assent_evidence_at datetime NOT NULL,assent_uncertainty_code varchar(128) NULL,version_fingerprint char(64) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,issuance_reason_code varchar(64) NOT NULL,issued_at datetime NOT NULL,issued_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY option_version(proposal_option_id,version_number),UNIQUE KEY supersedes_version(supersedes_proposal_version_id),UNIQUE KEY command_key_digest(command_key_digest),UNIQUE KEY option_fingerprint(proposal_option_id,version_fingerprint),KEY exact_version(proposal_family_id,proposal_option_id,version_number),KEY source_assent(source_assent_id,source_assent_version),KEY booking_request_id(booking_request_id),KEY coordination_case_id(coordination_case_id),KEY candidate_id(candidate_id),KEY teacher_id(teacher_id),KEY course_id(course_id)) ENGINE=InnoDB $c"
		); foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}
	}
	/** Phase 2A.2-E: immutable, privacy-minimised provisional acceptance evidence. */
	private static function install_provisional_acceptance_evidence(): void { global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$sql="CREATE TABLE {$p}proposal_acceptance_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,booking_request_id bigint unsigned NOT NULL,coordination_case_id bigint unsigned NOT NULL,proposal_family_id bigint unsigned NOT NULL,proposal_option_id bigint unsigned NOT NULL,proposal_version_id bigint unsigned NOT NULL,family_uid char(26) NOT NULL,option_uid char(26) NOT NULL,version_uid char(26) NOT NULL,version_number bigint unsigned NOT NULL,version_fingerprint char(64) NOT NULL,event_kind varchar(32) NOT NULL,prospective_subject_ref varchar(64) NOT NULL,accepting_subject_state varchar(32) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference char(64) NOT NULL,evidence_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY command_key_digest(command_key_digest),KEY exact_target(proposal_family_id,proposal_option_id,proposal_version_id),KEY proposal_version_id(proposal_version_id),KEY booking_request_id(booking_request_id),KEY coordination_case_id(coordination_case_id)) ENGINE=InnoDB $c"; dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');
	}
	/** Phase 2A.2-F: human-reviewed Student identity and bounded acceptance authority facts. */
	private static function install_student_identity_acceptance_authority():void{global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}booking_request_identity_resolution_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,booking_request_id bigint unsigned NOT NULL,prospective_subject_ref varchar(64) NOT NULL,resolution_sequence int unsigned NOT NULL,outcome varchar(16) NOT NULL,student_id bigint unsigned NULL,verification_basis varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference varchar(128) NOT NULL,evidence_at datetime NOT NULL,verified_at datetime NOT NULL,verified_by bigint unsigned NOT NULL,supersedes_resolution_event_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY request_sequence(booking_request_id,resolution_sequence),KEY request_outcome(booking_request_id,outcome),KEY student_id(student_id),KEY supersedes_resolution_event_id(supersedes_resolution_event_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}student_acceptance_capacity_classifications (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,student_id bigint unsigned NOT NULL,classification varchar(16) NOT NULL,verification_basis varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference varchar(128) NOT NULL,evidence_at datetime NOT NULL,classified_at datetime NOT NULL,classified_by bigint unsigned NOT NULL,supersedes_classification_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY student_classified(student_id,classified_at),KEY supersedes_classification_id(supersedes_classification_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}student_acceptance_authority_grants (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,student_id bigint unsigned NOT NULL,acting_wordpress_user_id bigint unsigned NOT NULL,authority_type varchar(32) NOT NULL,authority_scope varchar(32) NOT NULL,state varchar(16) NOT NULL,active_slot tinyint unsigned NULL,effective_from datetime NOT NULL,effective_until datetime NULL,verification_basis varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference varchar(128) NOT NULL,evidence_at datetime NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,granted_at datetime NOT NULL,granted_by bigint unsigned NOT NULL,revoked_at datetime NULL,revoked_by bigint unsigned NULL,superseded_at datetime NULL,superseded_by_grant_id bigint unsigned NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY current_authority(student_id,acting_wordpress_user_id,authority_scope,active_slot),KEY student_current(student_id,state,effective_from,effective_until),KEY principal_current(acting_wordpress_user_id,state,effective_from,effective_until),KEY superseded_by_grant_id(superseded_by_grant_id)) ENGINE=InnoDB $c"
		);foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}
		$request=$p.'booking_requests';$student=$p.'students';$link=$p.'student_principal_links';
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$request} LIKE 'current_identity_resolution_id'")){if($wpdb->query("ALTER TABLE {$request} ADD COLUMN current_identity_resolution_id bigint unsigned NULL, ADD KEY current_identity_resolution_id(current_identity_resolution_id)")===false)throw new \RuntimeException('Migration operation failed');}
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$student} LIKE 'current_acceptance_capacity_classification_id'")){if($wpdb->query("ALTER TABLE {$student} ADD COLUMN current_acceptance_capacity_classification_id bigint unsigned NULL, ADD KEY current_acceptance_capacity_classification_id(current_acceptance_capacity_classification_id)")===false)throw new \RuntimeException('Migration operation failed');}
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$link} LIKE 'link_sequence'")){if($wpdb->query("ALTER TABLE {$link} ADD COLUMN link_sequence int unsigned NOT NULL DEFAULT 1, ADD COLUMN active_slot tinyint unsigned NULL, ADD COLUMN version bigint unsigned NOT NULL DEFAULT 1, ADD COLUMN verification_basis varchar(64) NULL, ADD COLUMN evidence_channel varchar(32) NULL, ADD COLUMN evidence_reference varchar(128) NULL, ADD COLUMN evidence_at datetime NULL, ADD COLUMN updated_at datetime NULL, ADD COLUMN updated_by bigint unsigned NULL, ADD COLUMN superseded_at datetime NULL, ADD COLUMN superseded_by bigint unsigned NULL, ADD COLUMN superseded_by_link_id bigint unsigned NULL")===false)throw new \RuntimeException('Migration operation failed');$now=gmdate('Y-m-d H:i:s');if($wpdb->query($wpdb->prepare("UPDATE {$link} SET active_slot=IF(status='active',1,NULL),verification_basis='legacy_reviewed_record',evidence_channel='legacy_migration',evidence_reference='legacy-student-principal-link',evidence_at=linked_at,updated_at=%s,updated_by=COALESCE(linked_by,0) WHERE verification_basis IS NULL",$now))===false)throw new \RuntimeException('Migration operation failed');if($wpdb->query("ALTER TABLE {$link} MODIFY verification_basis varchar(64) NOT NULL, MODIFY evidence_channel varchar(32) NOT NULL, MODIFY evidence_reference varchar(128) NOT NULL, MODIFY evidence_at datetime NOT NULL, MODIFY updated_at datetime NOT NULL, MODIFY updated_by bigint unsigned NOT NULL")===false)throw new \RuntimeException('Migration operation failed');}
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$link} LIKE 'superseded_by_link_id'")){if($wpdb->query("ALTER TABLE {$link} ADD COLUMN superseded_at datetime NULL, ADD COLUMN superseded_by bigint unsigned NULL, ADD COLUMN superseded_by_link_id bigint unsigned NULL")===false)throw new \RuntimeException('Migration operation failed');}
		foreach(array('student_id','wordpress_user_id')as$old)if(self::has_index($link,$old,true)&&$wpdb->query("ALTER TABLE {$link} DROP INDEX {$old}")===false)throw new \RuntimeException('Migration operation failed');
		foreach(array("ADD UNIQUE KEY student_sequence(student_id,link_sequence)","ADD UNIQUE KEY student_active(student_id,active_slot)","ADD UNIQUE KEY principal_active(wordpress_user_id,active_slot)","ADD KEY principal_history(wordpress_user_id)","ADD KEY principal_supersession(superseded_by_link_id)")as$clause){$name=preg_match('/KEY ([a-z_]+)/',$clause,$m)?$m[1]:'';if($name!==''&&!self::has_index($link,$name,str_starts_with($clause,'ADD UNIQUE')))if($wpdb->query("ALTER TABLE {$link} {$clause}")===false)throw new \RuntimeException('Migration operation failed');}
		$foreign=(string)$wpdb->get_var($wpdb->prepare("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND CONSTRAINT_NAME='fk_student_principal_superseded_by'",$link));if($foreign===''){if($wpdb->query("ALTER TABLE {$link} ADD CONSTRAINT fk_student_principal_superseded_by FOREIGN KEY (superseded_by_link_id) REFERENCES {$link}(id) ON DELETE SET NULL")===false)throw new \RuntimeException('Migration operation failed');}
	}
	private static function install_final_acceptance_arrangement_foundation():void{global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();$tables=array(
		"CREATE TABLE {$p}accepted_service_arrangements (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,booking_request_id bigint unsigned NOT NULL,coordination_case_id bigint unsigned NOT NULL,proposal_family_id bigint unsigned NOT NULL,proposal_option_id bigint unsigned NOT NULL,proposal_version_id bigint unsigned NOT NULL,provisional_acceptance_event_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,family_uid char(26) NOT NULL,option_uid char(26) NOT NULL,version_uid char(26) NOT NULL,version_number bigint unsigned NOT NULL,version_fingerprint char(64) NOT NULL,prospective_subject_ref varchar(64) NOT NULL,course_id bigint unsigned NULL,unresolved_course_spec varchar(128) NULL,delivery_mode varchar(32) NOT NULL,location_scope varchar(64) NOT NULL,frequency_per_week tinyint unsigned NOT NULL,expected_duration_minutes smallint unsigned NOT NULL,schedule_constraints varchar(255) NOT NULL,commencement_window_start datetime NOT NULL,commencement_window_end datetime NOT NULL,timezone varchar(64) NOT NULL,conditions_code varchar(128) NULL,arrangement_fingerprint char(64) NOT NULL,identity_resolution_event_id bigint unsigned NOT NULL,identity_resolution_sequence int unsigned NOT NULL,capacity_classification_id bigint unsigned NOT NULL,capacity_classification varchar(16) NOT NULL,authority_route varchar(32) NOT NULL,accepting_wordpress_user_id bigint unsigned NOT NULL,principal_link_id bigint unsigned NULL,principal_link_version bigint unsigned NULL,guardian_grant_id bigint unsigned NULL,guardian_grant_version bigint unsigned NULL,confirmation_value varchar(16) NOT NULL,confirmation_channel varchar(32) NOT NULL,confirmation_evidence_reference char(64) NOT NULL,confirmed_at datetime NOT NULL,accepted_at datetime NOT NULL,accepted_by bigint unsigned NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY proposal_family_id(proposal_family_id),UNIQUE KEY proposal_option_id(proposal_option_id),UNIQUE KEY command_key_digest(command_key_digest),KEY booking_request_id(booking_request_id),KEY coordination_case_id(coordination_case_id),KEY proposal_version_id(proposal_version_id),KEY provisional_acceptance_event_id(provisional_acceptance_event_id),KEY student_id(student_id),KEY accepting_wordpress_user_id(accepting_wordpress_user_id)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}proposal_option_outcome_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,proposal_family_id bigint unsigned NOT NULL,proposal_option_id bigint unsigned NOT NULL,proposal_version_id bigint unsigned NOT NULL,accepted_service_arrangement_id bigint unsigned NOT NULL,outcome varchar(24) NOT NULL,version_uid char(26) NOT NULL,version_number bigint unsigned NOT NULL,version_fingerprint char(64) NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY proposal_option_id(proposal_option_id),KEY family_outcome(proposal_family_id,outcome),KEY accepted_service_arrangement_id(accepted_service_arrangement_id),KEY proposal_version_id(proposal_version_id)) ENGINE=InnoDB $c"
		);foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}}
	/** Phase 2A.2-H: canonical Student + Course Enrolment storage only; no creation authority. */
	private static function install_canonical_enrolment_foundation():void{global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();$enrolments=$p.'enrolments';
		$teacher=$wpdb->get_row("SHOW COLUMNS FROM {$enrolments} LIKE 'teacher_id'");if(!$teacher)throw new \RuntimeException('Migration operation failed: missing legacy Enrolment teacher');if($teacher->Null!=='YES'&&$wpdb->query("ALTER TABLE {$enrolments} MODIFY teacher_id bigint unsigned NULL")===false)throw new \RuntimeException('Migration operation failed');
		$columns=array('record_model'=>"varchar(48) NOT NULL DEFAULT 'legacy_phase1'",'accepted_service_arrangement_id'=>'bigint unsigned NULL','lifecycle_state'=>'varchar(24) NULL','applicable_slot'=>'tinyint unsigned NULL','predecessor_enrolment_id'=>'bigint unsigned NULL','lineage_meaning'=>'varchar(48) NULL');foreach($columns as$name=>$definition)if(!$wpdb->get_row("SHOW COLUMNS FROM {$enrolments} LIKE '{$name}'")&&$wpdb->query("ALTER TABLE {$enrolments} ADD COLUMN {$name} {$definition}")===false)throw new \RuntimeException('Migration operation failed');
		foreach(array(array('record_model',false,'record_model'),array('accepted_service_arrangement_id',true,'accepted_service_arrangement_id'),array('student_course_applicable',true,'student_id,course_id,applicable_slot'),array('lifecycle_state',false,'lifecycle_state'),array('predecessor_enrolment_id',false,'predecessor_enrolment_id'))as$index)if(!self::has_index($enrolments,$index[0],$index[1])&&$wpdb->query('ALTER TABLE '.$enrolments.' ADD '.($index[1]?'UNIQUE ':'').'KEY '.$index[0].'('.$index[2].')')===false)throw new \RuntimeException('Migration operation failed');
		$sql="CREATE TABLE {$p}enrolment_lifecycle_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,enrolment_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,from_state varchar(24) NULL,to_state varchar(24) NOT NULL,lineage_meaning varchar(48) NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference varchar(128) NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY enrolment_sequence(enrolment_id,event_sequence),KEY enrolment_state(enrolment_id,to_state),KEY occurred_at(occurred_at)) ENGINE=InnoDB $c";dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');
	}
	/** Phase 2A.2-I: concrete identity serialization and immutable conversion success evidence. */
	private static function install_enrolment_conversion_authority():void{global$wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();$tables=array(
		"CREATE TABLE {$p}enrolment_identity_roots (id bigint unsigned NOT NULL AUTO_INCREMENT,student_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY student_course(student_id,course_id)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}enrolment_conversion_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,accepted_service_arrangement_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),UNIQUE KEY accepted_service_arrangement_id(accepted_service_arrangement_id),UNIQUE KEY enrolment_id(enrolment_id)) ENGINE=InnoDB $c"
	);foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}}
	/** Phase 2A.2-J: first-class Teacher Assignment authority and immutable evidence. */
	private static function install_teacher_assignment_foundation():void{global$wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();$tables=array(
		"CREATE TABLE {$p}teacher_assignments (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,enrolment_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,assignment_sequence int unsigned NOT NULL,state varchar(24) NOT NULL,applicable_slot tinyint unsigned NULL,predecessor_assignment_id bigint unsigned NULL,assignment_origin varchar(32) NOT NULL,source_accepted_service_arrangement_id bigint unsigned NULL,assigned_at datetime NOT NULL,assigned_by bigint unsigned NOT NULL,terminated_at datetime NULL,terminated_by bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY enrolment_sequence(enrolment_id,assignment_sequence),UNIQUE KEY enrolment_applicable(enrolment_id,applicable_slot),UNIQUE KEY predecessor_assignment_id(predecessor_assignment_id),UNIQUE KEY source_arrangement(source_accepted_service_arrangement_id),KEY teacher_applicable(teacher_id,applicable_slot),KEY state(state)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}teacher_assignment_lifecycle_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,assignment_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_kind varchar(32) NOT NULL,from_state varchar(24) NULL,to_state varchar(24) NOT NULL,predecessor_assignment_id bigint unsigned NULL,reason_code varchar(64) NOT NULL,evidence_route varchar(32) NOT NULL,evidence_basis varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,source_accepted_service_arrangement_id bigint unsigned NULL,source_assent_snapshot_id bigint unsigned NULL,source_assent_id bigint unsigned NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY assignment_sequence(assignment_id,event_sequence),KEY assignment_state(assignment_id,to_state),KEY source_arrangement(source_accepted_service_arrangement_id),KEY source_assent(source_assent_id),KEY occurred_at(occurred_at)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}teacher_assignment_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(32) NOT NULL,operation varchar(24) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,enrolment_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,result_assignment_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY enrolment_operation(enrolment_id,operation),KEY result_assignment_id(result_assignment_id)) ENGINE=InnoDB $c"
		);foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}}
	/** Phase 2A.2-K: canonical Enrolment + server-owned sequence Term storage only; no creation authority. */
	private static function install_canonical_term_foundation():void{global$wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();$terms=$p.'terms';
		$columns=array('record_model'=>"varchar(48) NOT NULL DEFAULT 'legacy_phase1'",'lifecycle_state'=>'varchar(24) NULL','applicable_slot'=>'tinyint unsigned NULL');foreach($columns as$name=>$definition)if(!$wpdb->get_row("SHOW COLUMNS FROM {$terms} LIKE '{$name}'")&&$wpdb->query("ALTER TABLE {$terms} ADD COLUMN {$name} {$definition}")===false)throw new \RuntimeException('Migration operation failed');
		foreach(array(array('record_model',false,'record_model'),array('lifecycle_state',false,'lifecycle_state'),array('enrolment_applicable',true,'enrolment_id,applicable_slot'))as$index)if(!self::has_index($terms,$index[0],$index[1])&&$wpdb->query('ALTER TABLE '.$terms.' ADD '.($index[1]?'UNIQUE ':'').'KEY '.$index[0].'('.$index[2].')')===false)throw new \RuntimeException('Migration operation failed');
		$sql="CREATE TABLE {$p}term_lifecycle_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,term_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,from_state varchar(24) NULL,to_state varchar(24) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY term_sequence(term_id,event_sequence),KEY term_state(term_id,to_state),KEY occurred_at(occurred_at)) ENGINE=InnoDB $c";dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');
	}
	/** Phase 2A.2-L: durable command evidence for canonical Term authority. */
	private static function install_canonical_term_authority():void{global$wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();$sql="CREATE TABLE {$p}term_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(32) NOT NULL,operation varchar(24) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,enrolment_id bigint unsigned NOT NULL,expected_term_id bigint unsigned NULL,expected_from_state varchar(24) NULL,result_term_id bigint unsigned NOT NULL,result_state varchar(24) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY enrolment_operation(enrolment_id,operation),KEY result_term_id(result_term_id)) ENGINE=InnoDB $c";dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}
	/** Phase 2A.2-M0: immutable canonical Enrolment lifecycle command evidence. */
	private static function install_canonical_enrolment_lifecycle_authority():void{global$wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();$sql="CREATE TABLE {$p}enrolment_lifecycle_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(24) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,enrolment_id bigint unsigned NOT NULL,expected_from_state varchar(24) NOT NULL,result_state varchar(24) NOT NULL,result_event_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),UNIQUE KEY result_event_id(result_event_id),KEY enrolment_operation(enrolment_id,operation)) ENGINE=InnoDB $c";dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}
	/** Phase 2A.2-M: isolated canonical Lesson storage; legacy Lesson rows remain untouched. */
	private static function install_canonical_lesson_authority():void{global$wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();$lessons=$p.'lessons';$columns=array('record_model'=>"varchar(48) NOT NULL DEFAULT 'legacy_phase1'",'lifecycle_state'=>'varchar(24) NULL','canonical_sequence'=>'int unsigned NULL','teacher_assignment_id'=>'bigint unsigned NULL','canonical_replacement_origin_lesson_id'=>'bigint unsigned NULL');foreach($columns as$name=>$definition)if(!$wpdb->get_row("SHOW COLUMNS FROM {$lessons} LIKE '{$name}'")&&$wpdb->query("ALTER TABLE {$lessons} ADD COLUMN {$name} {$definition}")===false)throw new \RuntimeException('Migration operation failed');foreach(array(array('record_model',false,'record_model'),array('term_canonical_sequence',true,'term_id,canonical_sequence'),array('canonical_replacement_origin',true,'canonical_replacement_origin_lesson_id'),array('term_canonical_lifecycle',false,'term_id,record_model,lifecycle_state'))as$index)if(!self::has_index($lessons,$index[0],$index[1])&&$wpdb->query('ALTER TABLE '.$lessons.' ADD '.($index[1]?'UNIQUE ':'').'KEY '.$index[0].'('.$index[2].')')===false)throw new \RuntimeException('Migration operation failed');$tables=array("CREATE TABLE {$p}canonical_lesson_lifecycle_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,from_state varchar(24) NULL,to_state varchar(24) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY lesson_sequence(lesson_id,event_sequence),KEY lesson_state(lesson_id,to_state)) ENGINE=InnoDB $c","CREATE TABLE {$p}canonical_lesson_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(32) NOT NULL,operation varchar(24) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,enrolment_id bigint unsigned NOT NULL,term_id bigint unsigned NOT NULL,expected_teacher_assignment_id bigint unsigned NULL,expected_lesson_id bigint unsigned NULL,expected_from_state varchar(24) NULL,replacement_origin_lesson_id bigint unsigned NULL,result_lesson_id bigint unsigned NOT NULL,result_state varchar(24) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY term_operation(term_id,operation),KEY result_lesson_id(result_lesson_id)) ENGINE=InnoDB $c");foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed');}}
	private static function private_digest(string $value,string $kind): ?string { if($kind==='email')$value=strtolower(trim($value));if($kind==='phone')$value=(string)preg_replace('/[^0-9+]/','',$value);return $value===''?null:hash_hmac('sha256','contact:'.$value,wp_salt('dzn_booking_request_intake')); }
	private static function verify_principal_invitation_schema(): void { global $wpdb; $p=$wpdb->prefix.'dzn_'; $spec=array('teacher_onboarding_states'=>array('teacher_id','state'),'teacher_principal_links'=>array('teacher_id','wordpress_user_id'),'student_principal_links'=>array('student_id','wordpress_user_id'),'teacher_invitations'=>array('teacher_id','recipient_digest'),'teacher_invitation_generations'=>array('recipient_snapshot','recipient_digest','secret_digest','delivery_key'),'student_account_invitations'=>array('student_id','recipient_digest'),'student_account_invitation_generations'=>array('secret_digest','delivery_key'),'account_claim_attempts'=>array('command_key','generation_id','state'),'platform_audit_events'=>array('idempotency_key','event_type'),'platform_outbox'=>array('idempotency_key','status')); foreach($spec as $table=>$columns){if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$p.$table))!==$p.$table)throw new \RuntimeException('Migration verification failed: missing '.$table); foreach($columns as $column){if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}} foreach(array(array('teacher_principal_links','teacher_id',true),array('teacher_principal_links','wordpress_user_id',true),array('student_principal_links','status',false),array('teacher_invitations','teacher_id',true),array('teacher_invitation_generations','invitation_generation',true),array('teacher_invitation_generations','secret_digest',true),array('teacher_invitation_generations','delivery_key',true),array('student_account_invitations','student_id',true),array('student_account_invitation_generations','invitation_generation',true),array('student_account_invitation_generations','secret_digest',true),array('student_account_invitation_generations','delivery_key',true),array('account_claim_attempts','command_key',true),array('account_claim_attempts','generation_owner',true),array('platform_audit_events','idempotency_key',true),array('platform_outbox','idempotency_key',true)) as $index){if(!self::has_index($p.$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: principal index '.$index[0].'.'.$index[1]);}}
	private static function has_index(string $table,string $index,bool $unique):bool { global $wpdb; $row=$wpdb->get_row($wpdb->prepare("SHOW INDEX FROM {$table} WHERE Key_name=%s",$index)); return $row && (!$unique || (int)$row->Non_unique===0); }
	private static function verify_delivery_preparation_schema(): void { global $wpdb; $table=$wpdb->prefix.'dzn_teacher_invitation_generations'; foreach(array('recipient_snapshot'=>'varchar(320)','recipient_digest'=>'char(64)','secret_digest'=>'char(64)') as $column=>$type){$row=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'");if(!$row||strtolower($row->Type)!==$type||$row->Null!=='YES')throw new \RuntimeException('Migration verification failed: invitation recipient/secret field '.$column);} foreach(array('delivery_prepared_at','delivery_attempt_count') as $column){if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing delivery preparation field '.$column);} }
	private static function verify_teaching_eligibility_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$tables=array('teacher_course_eligibilities'=>array('teacher_id','course_id','status','version'),'instrument_intro_course_defaults'=>array('instrument_id','course_id','status','version'),'teacher_accepting_states'=>array('teacher_id','state','version'));foreach($tables as $table=>$columns){if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$p.$table))!==$p.$table)throw new \RuntimeException('Migration verification failed: missing '.$table);foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}foreach(array(array('teacher_course_eligibilities','teacher_course',true),array('teacher_course_eligibilities','teacher_status',false),array('teacher_course_eligibilities','course_status',false),array('instrument_intro_course_defaults','instrument_id',true),array('instrument_intro_course_defaults','course_status',false),array('teacher_accepting_states','teacher_id',true))as$index)if(!self::has_index($p.$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: teaching eligibility index '.$index[0].'.'.$index[1]);}
	private static function verify_teacher_availability_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$tables=array('teacher_availability_profiles'=>array('teacher_id','timezone','status','version'),'teacher_availability_rules'=>array('profile_id','teacher_id','weekday','local_start_time','local_end_time','state','timezone','status','version'),'teacher_availability_exceptions'=>array('profile_id','teacher_id','local_date','all_day','local_start_time','local_end_time','state','timezone','status','version'));
		foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',$physical));if(!is_string($engine)||strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: availability table must use InnoDB: '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}
		$ruleIndex=$wpdb->get_row("SHOW COLUMNS FROM {$p}teacher_availability_rules LIKE 'instrument_id'")?array('rule_identity_instrument',array('teacher_id','instrument_id','weekday','local_start_time','local_end_time','state','timezone')):array('rule_identity',array('teacher_id','weekday','local_start_time','local_end_time','state','timezone'));
		if(!self::has_index_columns($p.'teacher_availability_rules',$ruleIndex[0],true,$ruleIndex[1]))throw new \RuntimeException('Migration verification failed: availability rule index');
		foreach(array(array('teacher_availability_profiles','teacher_id',true,array('teacher_id')),array('teacher_availability_rules','profile_status',false,array('profile_id','status')),array('teacher_availability_rules','teacher_weekday',false,array('teacher_id','weekday')),array('teacher_availability_exceptions','exception_identity',true,array('teacher_id','local_date','all_day','local_start_time','local_end_time','state','timezone')),array('teacher_availability_exceptions','profile_status',false,array('profile_id','status')),array('teacher_availability_exceptions','teacher_date',false,array('teacher_id','local_date')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: availability index '.$index[0].'.'.$index[1]);
	}
	private static function verify_booking_request_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$tables=array('booking_requests'=>array('uid','reference_code','student_id','requested_instrument_id','selected_intro_course_id','lifecycle_status','resolution_state','retention_due_at','version'),'booking_request_contact_snapshots'=>array('booking_request_id','snapshot_sequence','full_name','email','mobile','country','city','timezone','communication_language','whatsapp_same_as_mobile','whatsapp_number','privacy_notice_version','privacy_notice_accepted','privacy_notice_accepted_at','submission_source'),'booking_request_requested_times'=>array('booking_request_id','sequence_number','local_date','local_start_time','timezone','starts_at_utc','instructional_ends_at_utc','occupied_ends_at_utc','instructional_duration_minutes','buffer_minutes','version'));foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical));if(!is_string($engine)||strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: booking request table must use InnoDB: '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}foreach(array(array('booking_requests','uid',true,array('uid')),array('booking_requests','reference_code',true,array('reference_code')),array('booking_request_contact_snapshots','request_snapshot',true,array('booking_request_id','snapshot_sequence')),array('booking_request_requested_times','request_sequence',true,array('booking_request_id','sequence_number')),array('booking_request_requested_times','request_time_fact',true,array('booking_request_id','local_date','local_start_time','timezone','instructional_duration_minutes','buffer_minutes')),array('booking_request_requested_times','request_start',false,array('booking_request_id','starts_at_utc')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: booking request index '.$index[0].'.'.$index[1]);}
	private static function verify_booking_request_intake_privacy_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$tables=array('booking_request_submission_keys'=>array('key_digest','payload_digest','state','booking_request_id','response_reference','expires_at'),'booking_request_duplicate_flags'=>array('booking_request_id','candidate_booking_request_id','signal_type','signal_digest','status','review_reason','reviewed_at','reviewed_by','closed_at','version'),'booking_request_privacy_tombstones'=>array('booking_request_id','erased_at','erased_by','reason_code','integrity_digest'));foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical));if(!is_string($engine)||strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: intake privacy table must use InnoDB: '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}foreach(array(array('booking_request_submission_keys','key_digest',true,array('key_digest')),array('booking_request_duplicate_flags','duplicate_signal',true,array('booking_request_id','candidate_booking_request_id','signal_type')),array('booking_request_privacy_tombstones','booking_request_id',true,array('booking_request_id')),array('booking_request_contact_snapshots','email_digest',false,array('email_digest')),array('booking_request_contact_snapshots','mobile_digest',false,array('mobile_digest')),array('booking_request_contact_snapshots','whatsapp_digest',false,array('whatsapp_digest')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: intake privacy index '.$index[0].'.'.$index[1]);}
	private static function verify_coordination_candidate_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$tables=array('coordination_cases'=>array('uid','reference_code','booking_request_id','state','state_reason_code','version','created_at','updated_at','created_by','updated_by','closed_at','closed_by'),'coordination_case_candidates'=>array('coordination_case_id','teacher_id','source','reason_code','status','status_reason_code','status_at','version','created_at','updated_at','created_by','updated_by'));foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical));if(!is_string($engine)||strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: coordination table must use InnoDB: '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}foreach(array(array('coordination_cases','uid',true,array('uid')),array('coordination_cases','reference_code',true,array('reference_code')),array('coordination_cases','booking_request_id',true,array('booking_request_id')),array('coordination_cases','state',false,array('state')),array('coordination_case_candidates','case_teacher',true,array('coordination_case_id','teacher_id')),array('coordination_case_candidates','case_status',false,array('coordination_case_id','status')),array('coordination_case_candidates','teacher_status',false,array('teacher_id','status')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: coordination index '.$index[0].'.'.$index[1]);}
	private static function verify_teacher_availability_assent_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$tables=array('teacher_availability_assent_snapshots'=>array('uid','booking_request_id','coordination_case_id','candidate_id','teacher_id','prospective_subject_ref','course_id','unresolved_course_spec','delivery_mode','location_scope','frequency_per_week','expected_duration_minutes','schedule_constraints','commencement_window_start','commencement_window_end','timezone','conditions_code','arrangement_fingerprint'),'teacher_availability_assents'=>array('uid','snapshot_id','booking_request_id','coordination_case_id','candidate_id','teacher_id','state','version','valid_until','review_by','recorded_at','attribution_type','teacher_actor_user_id','attested_by','attribution_basis','evidence_channel','evidence_reference','evidence_at','uncertainty_code','withdrawn_at','invalidated_at','state_reason_code','superseded_by_assent_id'));foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical));if(!is_string($engine)||strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: assent table must use InnoDB: '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}foreach(array(array('teacher_availability_assent_snapshots','uid',true,array('uid')),array('teacher_availability_assent_snapshots','candidate_fingerprint',true,array('candidate_id','arrangement_fingerprint')),array('teacher_availability_assents','uid',true,array('uid')),array('teacher_availability_assents','snapshot_current',false,array('snapshot_id','state','valid_until','review_by')),array('teacher_availability_assents','candidate_current',false,array('candidate_id','state','valid_until','review_by')),array('teacher_availability_assents','teacher_current',false,array('teacher_id','state','valid_until','review_by')),array('teacher_availability_assents','request_current',false,array('booking_request_id','state')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: assent index '.$index[0].'.'.$index[1]);foreach(array(array('teacher_availability_assent_snapshots','prospective_subject_ref','varchar(64)','NO'),array('teacher_availability_assent_snapshots','arrangement_fingerprint','char(64)','NO'),array('teacher_availability_assents','attribution_type','varchar(24)','NO'),array('teacher_availability_assents','attribution_basis','varchar(64)','NO'),array('teacher_availability_assents','evidence_reference','varchar(128)','NO'),array('teacher_availability_assents','evidence_at','datetime','NO'))as$shape){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");if(!$row||strtolower($row->Type)!==$shape[2]||$row->Null!==$shape[3])throw new \RuntimeException('Migration verification failed: assent attribution/identity structure '.$shape[0].'.'.$shape[1]);}}
	private static function verify_proposal_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$tables=array('proposal_families'=>array('uid','reference_code','booking_request_id','coordination_case_id','created_at','created_by'),'proposal_options'=>array('uid','reference_code','proposal_family_id','candidate_id','teacher_id','current_version_id','version','created_at','updated_at','created_by','updated_by'),'proposal_versions'=>array('uid','reference_code','proposal_family_id','proposal_option_id','version_number','supersedes_proposal_version_id','booking_request_id','coordination_case_id','candidate_id','teacher_id','source_assent_snapshot_id','source_assent_id','source_assent_uid','source_assent_version','prospective_subject_ref','course_id','unresolved_course_spec','delivery_mode','location_scope','frequency_per_week','expected_duration_minutes','schedule_constraints','commencement_window_start','commencement_window_end','timezone','conditions_code','arrangement_fingerprint','assent_valid_until','assent_review_by','assent_recorded_at','assent_attribution_type','assent_authority_actor_id','assent_attribution_basis','assent_evidence_channel','assent_evidence_reference','assent_evidence_at','assent_uncertainty_code','version_fingerprint','command_key_digest','command_payload_digest','issuance_reason_code','issued_at','issued_by','created_at','created_by'));foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical));if(!is_string($engine)||strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: Proposal table must use InnoDB: '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}
		foreach(array(array('proposal_families','uid',true,array('uid')),array('proposal_families','booking_request_id',true,array('booking_request_id')),array('proposal_families','coordination_case_id',true,array('coordination_case_id')),array('proposal_options','family_candidate',true,array('proposal_family_id','candidate_id')),array('proposal_options','family_teacher',true,array('proposal_family_id','teacher_id')),array('proposal_options','current_version_id',true,array('current_version_id')),array('proposal_versions','option_version',true,array('proposal_option_id','version_number')),array('proposal_versions','supersedes_version',true,array('supersedes_proposal_version_id')),array('proposal_versions','command_key_digest',true,array('command_key_digest')),array('proposal_versions','option_fingerprint',true,array('proposal_option_id','version_fingerprint')),array('proposal_versions','exact_version',false,array('proposal_family_id','proposal_option_id','version_number')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: Proposal index '.$index[0].'.'.$index[1]);
		foreach(array(array('proposal_versions','source_assent_uid','char(26)','NO'),array('proposal_versions','arrangement_fingerprint','char(64)','NO'),array('proposal_versions','version_fingerprint','char(64)','NO'),array('proposal_versions','command_key_digest','char(64)','NO'),array('proposal_versions','command_payload_digest','char(64)','NO'))as$shape){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");if(!$row||strtolower($row->Type)!==$shape[2]||$row->Null!==$shape[3])throw new \RuntimeException('Migration verification failed: Proposal identity structure '.$shape[0].'.'.$shape[1]);}
		if($wpdb->get_row("SHOW COLUMNS FROM {$p}proposal_versions LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: Proposal Version must be immutable');}
	private static function verify_provisional_acceptance_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$table=$p.'proposal_acceptance_events';if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing proposal_acceptance_events');$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));if(!is_string($engine)||strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: acceptance table must use InnoDB');foreach(array('uid','proposal_family_id','proposal_option_id','proposal_version_id','family_uid','option_uid','version_uid','version_number','version_fingerprint','event_kind','prospective_subject_ref','accepting_subject_state','evidence_channel','evidence_reference','command_key_digest','command_payload_digest')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing acceptance field '.$column);foreach(array(array('uid',true,array('uid')),array('command_key_digest',true,array('command_key_digest')),array('exact_target',false,array('proposal_family_id','proposal_option_id','proposal_version_id')),array('proposal_version_id',false,array('proposal_version_id')),array('booking_request_id',false,array('booking_request_id')),array('coordination_case_id',false,array('coordination_case_id')))as$index)if(!self::has_index_columns($table,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: acceptance index '.$index[0]);if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: acceptance evidence must be immutable');}
	private static function verify_student_identity_acceptance_authority_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$tables=array('booking_request_identity_resolution_events'=>array('uid','booking_request_id','prospective_subject_ref','resolution_sequence','outcome','student_id','verification_basis','evidence_channel','evidence_reference','evidence_at','verified_at','verified_by','supersedes_resolution_event_id'),'student_acceptance_capacity_classifications'=>array('uid','student_id','classification','verification_basis','evidence_channel','evidence_reference','evidence_at','classified_at','classified_by','supersedes_classification_id'),'student_acceptance_authority_grants'=>array('uid','student_id','acting_wordpress_user_id','authority_type','authority_scope','state','active_slot','effective_from','effective_until','verification_basis','evidence_channel','evidence_reference','evidence_at','version'));foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: authority table must use InnoDB');foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}foreach(array(array('booking_requests','current_identity_resolution_id',false,array('current_identity_resolution_id')),array('students','current_acceptance_capacity_classification_id',false,array('current_acceptance_capacity_classification_id')),array('booking_request_identity_resolution_events','request_sequence',true,array('booking_request_id','resolution_sequence')),array('student_principal_links','student_sequence',true,array('student_id','link_sequence')),array('student_principal_links','student_active',true,array('student_id','active_slot')),array('student_principal_links','principal_active',true,array('wordpress_user_id','active_slot')),array('student_principal_links','principal_supersession',false,array('superseded_by_link_id')),array('student_acceptance_authority_grants','current_authority',true,array('student_id','acting_wordpress_user_id','authority_scope','active_slot')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: authority index '.$index[0].'.'.$index[1]);foreach(array('link_sequence','active_slot','version','verification_basis','evidence_channel','evidence_reference','evidence_at','updated_at','updated_by','superseded_at','superseded_by','superseded_by_link_id')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}student_principal_links LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: student principal authority structure');$foreign=(string)$wpdb->get_var($wpdb->prepare("SELECT REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND CONSTRAINT_NAME='fk_student_principal_superseded_by' AND COLUMN_NAME='superseded_by_link_id'",$p.'student_principal_links'));if($foreign!=='id')throw new \RuntimeException('Migration verification failed: student principal supersession foreign key');}
	private static function verify_final_acceptance_arrangement_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$tables=array('accepted_service_arrangements'=>array('uid','booking_request_id','coordination_case_id','proposal_family_id','proposal_option_id','proposal_version_id','provisional_acceptance_event_id','student_id','teacher_id','version_fingerprint','arrangement_fingerprint','identity_resolution_event_id','capacity_classification_id','authority_route','confirmation_value','confirmation_evidence_reference','command_key_digest','command_payload_digest'),'proposal_option_outcome_events'=>array('uid','proposal_family_id','proposal_option_id','proposal_version_id','accepted_service_arrangement_id','outcome','version_fingerprint'));foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: final acceptance table must use InnoDB');foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);if($wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: final acceptance evidence must be immutable');}foreach(array(array('accepted_service_arrangements','uid',true,array('uid')),array('accepted_service_arrangements','proposal_family_id',true,array('proposal_family_id')),array('accepted_service_arrangements','proposal_option_id',true,array('proposal_option_id')),array('accepted_service_arrangements','command_key_digest',true,array('command_key_digest')),array('proposal_option_outcome_events','proposal_option_id',true,array('proposal_option_id')),array('proposal_option_outcome_events','family_outcome',false,array('proposal_family_id','outcome')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: final acceptance index '.$index[0].'.'.$index[1]);}
	private static function verify_canonical_enrolment_schema():void{global $wpdb;$p=$wpdb->prefix.'dzn_';$enrolments=$p.'enrolments';$events=$p.'enrolment_lifecycle_events';if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$enrolments)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: Enrolment table must use InnoDB');foreach(array('record_model','accepted_service_arrangement_id','lifecycle_state','applicable_slot','predecessor_enrolment_id','lineage_meaning')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$enrolments} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing enrolments.'.$column);$teacher=$wpdb->get_row("SHOW COLUMNS FROM {$enrolments} LIKE 'teacher_id'");$model=$wpdb->get_row("SHOW COLUMNS FROM {$enrolments} LIKE 'record_model'");if(!$teacher||$teacher->Null!=='YES')throw new \RuntimeException('Migration verification failed: canonical Teacher context must be nullable');if(!$model||$model->Null!=='NO'||$model->Default!=='legacy_phase1')throw new \RuntimeException('Migration verification failed: legacy Enrolment classification default');foreach(array(array('accepted_service_arrangement_id',true,array('accepted_service_arrangement_id')),array('student_course_applicable',true,array('student_id','course_id','applicable_slot')),array('record_model',false,array('record_model')),array('lifecycle_state',false,array('lifecycle_state')),array('predecessor_enrolment_id',false,array('predecessor_enrolment_id')))as$index)if(!self::has_index_columns($enrolments,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: canonical Enrolment index '.$index[0]);if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$events))!==$events||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$events)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: lifecycle event table must use InnoDB');foreach(array('uid','enrolment_id','event_sequence','from_state','to_state','reason_code','evidence_channel','evidence_reference','occurred_at','recorded_at','recorded_by','created_at','created_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing enrolment_lifecycle_events.'.$column);foreach(array(array('uid',true,array('uid')),array('enrolment_sequence',true,array('enrolment_id','event_sequence')),array('occurred_at',false,array('occurred_at')))as$index)if(!self::has_index_columns($events,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: lifecycle event index '.$index[0]);if($wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: lifecycle history must be append-only');}
	private static function verify_enrolment_conversion_schema():void{global$wpdb;$p=$wpdb->prefix.'dzn_';$tables=array('enrolment_identity_roots'=>array('student_id','course_id','created_at','created_by'),'enrolment_conversion_commands'=>array('uid','command_key_digest','command_payload_digest','accepted_service_arrangement_id','enrolment_id','created_at','created_by'));foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: conversion table '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: conversion field '.$table.'.'.$column);if($wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: conversion evidence must be immutable');}foreach(array(array('enrolment_identity_roots','student_course',true,array('student_id','course_id')),array('enrolment_conversion_commands','uid',true,array('uid')),array('enrolment_conversion_commands','command_key_digest',true,array('command_key_digest')),array('enrolment_conversion_commands','accepted_service_arrangement_id',true,array('accepted_service_arrangement_id')),array('enrolment_conversion_commands','enrolment_id',true,array('enrolment_id')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: conversion index '.$index[0].'.'.$index[1]);}
	private static function verify_teacher_assignment_schema():void{global$wpdb;$p=$wpdb->prefix.'dzn_';$tables=array(
		'teacher_assignments'=>array('uid','reference_code','enrolment_id','teacher_id','assignment_sequence','state','applicable_slot','predecessor_assignment_id','assignment_origin','source_accepted_service_arrangement_id','assigned_at','assigned_by','terminated_at','terminated_by','created_at','created_by'),
		'teacher_assignment_lifecycle_events'=>array('uid','assignment_id','event_sequence','event_kind','from_state','to_state','predecessor_assignment_id','reason_code','evidence_route','evidence_basis','evidence_channel','evidence_reference_digest','evidence_at','source_accepted_service_arrangement_id','source_assent_snapshot_id','source_assent_id','occurred_at','recorded_at','recorded_by','created_at','created_by'),
		'teacher_assignment_commands'=>array('uid','command_domain','operation','command_key_digest','command_payload_digest','enrolment_id','teacher_id','result_assignment_id','created_at','created_by')
	);foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: Teacher Assignment table '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: Teacher Assignment field '.$table.'.'.$column);if($table!=='teacher_assignments'&&$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: Teacher Assignment evidence must be immutable');}
		foreach(array(array('teacher_assignments','uid',true,array('uid')),array('teacher_assignments','enrolment_sequence',true,array('enrolment_id','assignment_sequence')),array('teacher_assignments','enrolment_applicable',true,array('enrolment_id','applicable_slot')),array('teacher_assignments','predecessor_assignment_id',true,array('predecessor_assignment_id')),array('teacher_assignments','source_arrangement',true,array('source_accepted_service_arrangement_id')),array('teacher_assignments','teacher_applicable',false,array('teacher_id','applicable_slot')),array('teacher_assignment_lifecycle_events','assignment_sequence',true,array('assignment_id','event_sequence')),array('teacher_assignment_commands','uid',true,array('uid')),array('teacher_assignment_commands','command_key_digest',true,array('command_key_digest')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: Teacher Assignment index '.$index[0].'.'.$index[1]);
		foreach(array(array('teacher_assignment_lifecycle_events','evidence_reference_digest','char(64)','NO'),array('teacher_assignment_commands','command_key_digest','char(64)','NO'),array('teacher_assignment_commands','command_payload_digest','char(64)','NO'))as$shape){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");if(!$row||strtolower($row->Type)!==$shape[2]||$row->Null!==$shape[3])throw new \RuntimeException('Migration verification failed: Teacher Assignment digest structure '.$shape[0].'.'.$shape[1]);}}
	private static function verify_canonical_term_schema():void{global$wpdb;$p=$wpdb->prefix.'dzn_';$terms=$p.'terms';$events=$p.'term_lifecycle_events';if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$terms)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: Term table must use InnoDB');foreach(array('record_model','lifecycle_state','applicable_slot')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$terms} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing terms.'.$column);$model=$wpdb->get_row("SHOW COLUMNS FROM {$terms} LIKE 'record_model'");if(!$model||$model->Null!=='NO'||$model->Default!=='legacy_phase1')throw new \RuntimeException('Migration verification failed: legacy Term classification default');if($wpdb->get_row("SHOW COLUMNS FROM {$terms} LIKE 'teacher_id'"))throw new \RuntimeException('Migration verification failed: Term must not contain Teacher authority');foreach(array(array('enrolment_sequence',true,array('enrolment_id','sequence_number')),array('enrolment_applicable',true,array('enrolment_id','applicable_slot')),array('record_model',false,array('record_model')),array('lifecycle_state',false,array('lifecycle_state')))as$index)if(!self::has_index_columns($terms,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: canonical Term index '.$index[0]);if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$events))!==$events||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$events)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: Term lifecycle event table must use InnoDB');foreach(array('uid','term_id','event_sequence','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','occurred_at','recorded_at','recorded_by','created_at','created_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing term_lifecycle_events.'.$column);foreach(array(array('uid',true,array('uid')),array('term_sequence',true,array('term_id','event_sequence')),array('occurred_at',false,array('occurred_at')))as$index)if(!self::has_index_columns($events,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: Term lifecycle event index '.$index[0]);$digest=$wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE 'evidence_reference_digest'");if(!$digest||strtolower($digest->Type)!=='char(64)'||$digest->Null!=='NO')throw new \RuntimeException('Migration verification failed: Term lifecycle evidence digest');if($wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: Term lifecycle history must be append-only');}
	private static function verify_canonical_term_authority_schema():void{global$wpdb;$p=$wpdb->prefix.'dzn_';$table=$p.'term_commands';if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: canonical Term command table');foreach(array('uid','command_domain','operation','command_key_digest','command_payload_digest','enrolment_id','expected_term_id','expected_from_state','result_term_id','result_state','created_at','created_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: canonical Term command field '.$column);foreach(array(array('uid',true,array('uid')),array('command_key_digest',true,array('command_key_digest')),array('enrolment_operation',false,array('enrolment_id','operation')),array('result_term_id',false,array('result_term_id')))as$index)if(!self::has_index_columns($table,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: canonical Term command index '.$index[0]);foreach(array('command_key_digest','command_payload_digest')as$column){$row=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'");if(!$row||strtolower($row->Type)!=='char(64)'||$row->Null!=='NO')throw new \RuntimeException('Migration verification failed: canonical Term command digest '.$column);}if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: canonical Term commands must be immutable');}
	private static function verify_canonical_enrolment_lifecycle_authority_schema():void{global$wpdb;$table=$wpdb->prefix.'dzn_enrolment_lifecycle_commands';if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: Enrolment lifecycle command table');foreach(array('uid','command_domain','operation','command_key_digest','command_payload_digest','enrolment_id','expected_from_state','result_state','result_event_id','created_at','created_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: Enrolment lifecycle command field '.$column);foreach(array(array('uid',true,array('uid')),array('command_key_digest',true,array('command_key_digest')),array('result_event_id',true,array('result_event_id')),array('enrolment_operation',false,array('enrolment_id','operation')))as$index)if(!self::has_index_columns($table,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: Enrolment lifecycle command index '.$index[0]);foreach(array('command_key_digest','command_payload_digest')as$column){$row=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'");if(!$row||strtolower($row->Type)!=='char(64)'||$row->Null!=='NO')throw new \RuntimeException('Migration verification failed: Enrolment lifecycle command digest '.$column);}foreach(array('updated_at','raw_key','evidence_reference')as$column)if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: Enrolment lifecycle commands must be immutable and digest-only');}
	private static function verify_canonical_lesson_authority_schema():void{global$wpdb;$p=$wpdb->prefix.'dzn_';$lessons=$p.'lessons';if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$lessons)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: Lesson table must use InnoDB');foreach(array('record_model','lifecycle_state','canonical_sequence','teacher_assignment_id','canonical_replacement_origin_lesson_id')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$lessons} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: canonical Lesson field '.$column);$model=$wpdb->get_row("SHOW COLUMNS FROM {$lessons} LIKE 'record_model'");if(!$model||$model->Default!=='legacy_phase1')throw new \RuntimeException('Migration verification failed: legacy Lesson classification default');foreach(array(array('term_canonical_sequence',true,array('term_id','canonical_sequence')),array('canonical_replacement_origin',true,array('canonical_replacement_origin_lesson_id')))as$index)if(!self::has_index_columns($lessons,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: canonical Lesson index '.$index[0]);foreach(array('canonical_lesson_lifecycle_events'=>array('uid','lesson_id','event_sequence','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','occurred_at','recorded_at','recorded_by','created_at','created_by'),'canonical_lesson_commands'=>array('uid','command_domain','operation','command_key_digest','command_payload_digest','enrolment_id','term_id','result_lesson_id','result_state','created_at','created_by'))as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: canonical Lesson table '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: canonical Lesson field '.$table.'.'.$column);}foreach(array(array($p.'canonical_lesson_lifecycle_events','lesson_sequence',true,array('lesson_id','event_sequence')),array($p.'canonical_lesson_commands','command_key_digest',true,array('command_key_digest')))as$index)if(!self::has_index_columns($index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: canonical Lesson evidence index '.$index[1]);}
	private static function install_post_intro_enrolment_automation():void{
		global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		$snapshots=$p.'booking_request_contact_snapshots';
		$attestationColumn=$wpdb->get_row("SHOW COLUMNS FROM {$snapshots} LIKE 'adult_self_attested'");
		if(!$attestationColumn){
			if($wpdb->query("ALTER TABLE {$snapshots} ADD COLUMN adult_self_attested tinyint(1) NOT NULL DEFAULT 0 AFTER privacy_notice_accepted_at")===false)throw new \RuntimeException('Post-intro migration failed: adult attestation field');
		}elseif(strtolower((string)$attestationColumn->Type)!=='tinyint(1)'||(string)$attestationColumn->Null!=='NO'){
			if($wpdb->query("ALTER TABLE {$snapshots} MODIFY COLUMN adult_self_attested tinyint(1) NOT NULL DEFAULT 0")===false)throw new \RuntimeException('Post-intro migration failed: adult attestation repair');
		}
		$lessons=$p.'lessons';
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$lessons} LIKE 'booking_request_id'")){
			if($wpdb->query("ALTER TABLE {$lessons} ADD COLUMN booking_request_id bigint unsigned NULL, ADD UNIQUE KEY booking_request_id(booking_request_id)")===false)throw new \RuntimeException('Post-intro migration failed: Lesson booking provenance field');
		}elseif(!self::has_index($lessons,'booking_request_id',true)){
			if($wpdb->query("ALTER TABLE {$lessons} ADD UNIQUE KEY booking_request_id(booking_request_id)")===false)throw new \RuntimeException('Post-intro migration failed: Lesson booking provenance index');
		}
		$tables=array(
			"CREATE TABLE {$p}booking_request_intro_outcomes (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,booking_request_id bigint unsigned NOT NULL,confirmation_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,outcome varchar(24) NOT NULL,note varchar(500) NULL,occurred_at datetime NOT NULL,source varchar(24) NOT NULL,recorded_by bigint unsigned NOT NULL,recorded_at datetime NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY booking_request_id(booking_request_id),UNIQUE KEY confirmation_id(confirmation_id),KEY outcome(outcome),KEY teacher_recorded(teacher_id,recorded_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}post_intro_preparations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,booking_request_id bigint unsigned NOT NULL,outcome_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,intro_lesson_id bigint unsigned NULL,standard_course_id bigint unsigned NULL,product_id bigint unsigned NULL,region_code char(2) NULL,coordination_case_id bigint unsigned NULL,candidate_id bigint unsigned NULL,assent_id bigint unsigned NULL,proposal_family_id bigint unsigned NULL,proposal_option_id bigint unsigned NULL,proposal_version_id bigint unsigned NULL,provisional_event_id bigint unsigned NULL,arrangement_id bigint unsigned NULL,enrolment_id bigint unsigned NULL,continuation_case_id bigint unsigned NULL,slot_authority_id bigint unsigned NULL,reservation_id bigint unsigned NULL,offer_id bigint unsigned NULL,offer_uid char(26) NULL,pattern_id bigint unsigned NULL,state varchar(32) NOT NULL,exception_code varchar(64) NULL,exception_detail varchar(500) NULL,prepared_at datetime NULL,student_action_at datetime NULL,teacher_notified_at datetime NULL,last_attempt_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY booking_request_id(booking_request_id),UNIQUE KEY outcome_id(outcome_id),KEY state(state),KEY arrangement(arrangement_id),KEY continuation_case(continuation_case_id),KEY intro_lesson(intro_lesson_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}post_intro_activation_jobs (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,purchase_id bigint unsigned NOT NULL,preparation_id bigint unsigned NOT NULL,offer_id bigint unsigned NOT NULL,entitlement_id bigint unsigned NULL,state varchar(24) NOT NULL,attempt_count int unsigned NOT NULL DEFAULT 0,next_attempt_at datetime NULL,lease_token_digest char(64) NULL,lease_expires_at datetime NULL,last_error_code varchar(64) NULL,last_error_detail varchar(500) NULL,checkpoint varchar(48) NULL,completed_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY purchase_id(purchase_id),KEY dispatch_state(state,next_attempt_at),KEY preparation_id(preparation_id)) ENGINE=InnoDB $c",
		);
		foreach($tables as $sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Post-intro migration failed: table creation');}
		self::verify_post_intro_enrolment_automation_schema();
	}
	private static function verify_post_intro_enrolment_automation_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$snapshots=$p.'booking_request_contact_snapshots';$row=$wpdb->get_row("SHOW COLUMNS FROM {$snapshots} LIKE 'adult_self_attested'");
		if(!$row||strtolower($row->Type)!=='tinyint(1)'||$row->Null!=='NO')throw new \RuntimeException('Migration verification failed: adult self-attestation field');
		$lessons=$p.'lessons';if(!$wpdb->get_row("SHOW COLUMNS FROM {$lessons} LIKE 'booking_request_id'"))throw new \RuntimeException('Migration verification failed: Lesson booking provenance field');
		if(!self::has_index($lessons,'booking_request_id',true))throw new \RuntimeException('Migration verification failed: Lesson booking provenance index');
		$tables=array(
			'booking_request_intro_outcomes'=>array('uid','booking_request_id','confirmation_id','teacher_id','student_id','outcome','note','occurred_at','source','recorded_by','recorded_at','created_at'),
			'post_intro_preparations'=>array('uid','booking_request_id','outcome_id','student_id','teacher_id','intro_lesson_id','standard_course_id','product_id','region_code','coordination_case_id','candidate_id','assent_id','proposal_family_id','proposal_option_id','proposal_version_id','provisional_event_id','arrangement_id','enrolment_id','continuation_case_id','slot_authority_id','reservation_id','offer_id','offer_uid','pattern_id','state','exception_code','exception_detail','prepared_at','student_action_at','teacher_notified_at','last_attempt_at','created_at','updated_at'),
			'post_intro_activation_jobs'=>array('uid','purchase_id','preparation_id','offer_id','entitlement_id','state','attempt_count','next_attempt_at','lease_token_digest','lease_expires_at','last_error_code','last_error_detail','checkpoint','completed_at','created_at','updated_at'),
		);
		foreach($tables as $table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: post-intro table must use InnoDB: '.$table);foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}
		foreach(array(array('booking_request_intro_outcomes','uid',true,array('uid')),array('booking_request_intro_outcomes','booking_request_id',true,array('booking_request_id')),array('booking_request_intro_outcomes','confirmation_id',true,array('confirmation_id')),array('post_intro_preparations','uid',true,array('uid')),array('post_intro_preparations','booking_request_id',true,array('booking_request_id')),array('post_intro_preparations','outcome_id',true,array('outcome_id')),array('post_intro_preparations','state',false,array('state')),array('post_intro_activation_jobs','uid',true,array('uid')),array('post_intro_activation_jobs','purchase_id',true,array('purchase_id')),array('post_intro_activation_jobs','dispatch_state',false,array('state','next_attempt_at')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: post-intro index '.$index[0].'.'.$index[1]);
	}
	/**
	 * Teacher-initiated rescheduling proposals, their append-only decision history, and the
	 * recoverable notification/calendar dispatch jobs. No proposal row changes canonical Lesson
	 * schedule authority; only student acceptance may invoke the canonical scheduling service.
	 */
	private static function install_lesson_reschedule_authority():void{
		global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}student_schedule_roots (id bigint unsigned NOT NULL AUTO_INCREMENT,student_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY student_id(student_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}lesson_reschedule_proposals (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,schedule_version_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NOT NULL,term_id bigint unsigned NOT NULL,teacher_assignment_id bigint unsigned NOT NULL,proposed_starts_at_utc datetime NOT NULL,proposed_ends_at_utc datetime NOT NULL,proposed_occupied_ends_at_utc datetime NOT NULL,duration_minutes smallint unsigned NOT NULL,buffer_minutes smallint unsigned NOT NULL,schedule_timezone varchar(64) NOT NULL,local_wall_date date NOT NULL,local_wall_time time NOT NULL,state varchar(24) NOT NULL,pending_slot tinyint unsigned NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,decision_key_digest char(64) NULL,decided_at datetime NULL,decided_by bigint unsigned NULL,failure_code varchar(64) NULL,result_schedule_version_id bigint unsigned NULL,expires_at datetime NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),UNIQUE KEY decision_key_digest(decision_key_digest),UNIQUE KEY lesson_pending(lesson_id,pending_slot),KEY lesson_state(lesson_id,state),KEY student_state(student_id,state),KEY teacher_state(teacher_id,state),KEY schedule_version_id(schedule_version_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}lesson_reschedule_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,proposal_id bigint unsigned NOT NULL,proposal_uid char(26) NOT NULL,student_id bigint unsigned NOT NULL,authenticated_user_id bigint unsigned NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(24) NULL,to_state varchar(24) NOT NULL,expected_schedule_version_id bigint unsigned NULL,result_schedule_version_id bigint unsigned NULL,proposed_starts_at_utc datetime NULL,proposed_ends_at_utc datetime NULL,schedule_timezone varchar(64) NULL,command_key_digest char(64) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY proposal_sequence(proposal_id,event_sequence),KEY proposal_event(proposal_id,event_type),KEY decision_actor(authenticated_user_id,recorded_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}lesson_reschedule_notifications (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,proposal_id bigint unsigned NOT NULL,event_type varchar(32) NOT NULL,audience varchar(16) NOT NULL,channel varchar(16) NOT NULL,state varchar(16) NOT NULL,idempotency_key char(64) NOT NULL,attempt_count int unsigned NOT NULL DEFAULT 0,next_attempt_at datetime NULL,sent_at datetime NULL,last_error_code varchar(64) NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY idempotency_key(idempotency_key),KEY dispatch_state(state,next_attempt_at),KEY proposal_id(proposal_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}lesson_reschedule_calendar_jobs (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,proposal_id bigint unsigned NOT NULL,lesson_id bigint unsigned NOT NULL,from_schedule_version_id bigint unsigned NOT NULL,to_schedule_version_id bigint unsigned NOT NULL,state varchar(16) NOT NULL,idempotency_key char(64) NOT NULL,attempt_count int unsigned NOT NULL DEFAULT 0,next_attempt_at datetime NULL,lease_token_digest char(64) NULL,lease_expires_at datetime NULL,last_error_code varchar(64) NULL,completed_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY idempotency_key(idempotency_key),UNIQUE KEY proposal_id(proposal_id),KEY dispatch_state(state,next_attempt_at)) ENGINE=InnoDB $c",
		);
		foreach($tables as$sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: '.$wpdb->last_error);}
	}

	private static function verify_lesson_reschedule_authority_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$tables=array(
			'student_schedule_roots'=>array('student_id','created_at','created_by'),
			'lesson_reschedule_proposals'=>array('uid','lesson_id','schedule_version_id','teacher_id','student_id','enrolment_id','term_id','teacher_assignment_id','proposed_starts_at_utc','proposed_ends_at_utc','proposed_occupied_ends_at_utc','duration_minutes','buffer_minutes','schedule_timezone','local_wall_date','local_wall_time','state','pending_slot','command_key_digest','command_payload_digest','decision_key_digest','decided_at','decided_by','failure_code','result_schedule_version_id','version','created_at','created_by','updated_at','updated_by'),
			'lesson_reschedule_events'=>array('uid','proposal_id','proposal_uid','student_id','authenticated_user_id','event_sequence','event_type','from_state','to_state','expected_schedule_version_id','result_schedule_version_id','proposed_starts_at_utc','proposed_ends_at_utc','schedule_timezone','command_key_digest','reason_code','evidence_channel','evidence_reference_digest','recorded_at','recorded_by','created_at','created_by'),
			'lesson_reschedule_notifications'=>array('uid','proposal_id','event_type','audience','channel','state','idempotency_key','attempt_count','next_attempt_at','sent_at','last_error_code','created_at','updated_at'),
			'lesson_reschedule_calendar_jobs'=>array('uid','proposal_id','lesson_id','from_schedule_version_id','to_schedule_version_id','state','idempotency_key','attempt_count','next_attempt_at','lease_token_digest','lease_expires_at','last_error_code','completed_at','created_at','updated_at'),
		);
		foreach($tables as$table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical));if(!is_string($engine)||strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: reschedule table must use InnoDB: '.$table);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}
		foreach(array(array('student_schedule_roots','student_id',true,array('student_id')),array('lesson_reschedule_proposals','uid',true,array('uid')),array('lesson_reschedule_proposals','command_key_digest',true,array('command_key_digest')),array('lesson_reschedule_proposals','decision_key_digest',true,array('decision_key_digest')),array('lesson_reschedule_proposals','lesson_pending',true,array('lesson_id','pending_slot')),array('lesson_reschedule_proposals','lesson_state',false,array('lesson_id','state')),array('lesson_reschedule_events','proposal_sequence',true,array('proposal_id','event_sequence')),array('lesson_reschedule_notifications','idempotency_key',true,array('idempotency_key')),array('lesson_reschedule_calendar_jobs','idempotency_key',true,array('idempotency_key')))as$index)if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3]))throw new \RuntimeException('Migration verification failed: reschedule index '.$index[0].'.'.$index[1]);
		foreach(array(array('lesson_reschedule_proposals','command_key_digest'),array('lesson_reschedule_proposals','command_payload_digest'),array('lesson_reschedule_events','evidence_reference_digest'),array('lesson_reschedule_events','command_key_digest'),array('lesson_reschedule_notifications','idempotency_key'),array('lesson_reschedule_calendar_jobs','idempotency_key'))as$shape){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");if(!$row||strtolower((string)$row->Type)!=='char(64)'||$row->Null!=='NO')throw new \RuntimeException('Migration verification failed: reschedule digest '.$shape[0].'.'.$shape[1]);}
		if($wpdb->get_row("SHOW COLUMNS FROM {$p}lesson_reschedule_events LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: reschedule events must be append-only');
	}

	private static function dbdelta_sql(string $sql):string{
		$open=strpos($sql,'(');$engine=strripos($sql,') ENGINE=');if($open===false||$engine===false||$engine<=$open)return $sql;
		$head=substr($sql,0,$open+1);$body=substr($sql,$open+1,$engine-$open-1);$tail=substr($sql,$engine);$parts=array();$buf='';$depth=0;$len=strlen($body);
		for($i=0;$i<$len;$i++){ $ch=$body[$i]; if($ch==='(')$depth++; elseif($ch===')')$depth--; if($ch===','&&$depth===0){$parts[]=trim($buf);$buf='';continue;} $buf.=$ch; }
		if(trim($buf)!=='')$parts[]=trim($buf);
		foreach($parts as&$part){if(preg_match('/^PRIMARY\\s+KEY\\s*\\((.+)\\)$/i',$part,$m))$part='PRIMARY KEY  ('.$m[1].')';elseif(preg_match('/^UNIQUE\\s+KEY\\s+([^\\s(]+)\\s*\\((.+)\\)$/i',$part,$m))$part='UNIQUE KEY '.$m[1].' ('.$m[2].')';elseif(preg_match('/^KEY\\s+([^\\s(]+)\\s*\\((.+)\\)$/i',$part,$m))$part='KEY '.$m[1].' ('.$m[2].')';}
		unset($part);return $head."\n				".implode(",\n				",$parts)."\n			".$tail;
	}
	private static function is_bigint_unsigned_type(string $type):bool{return preg_match('/^bigint(?:\\(\\d+\\))? unsigned$/',strtolower(trim($type)))===1;}
	private static function has_index_columns(string $table,string $index,bool $unique,array $columns):bool{global $wpdb;$rows=$wpdb->get_results($wpdb->prepare("SHOW INDEX FROM {$table} WHERE Key_name=%s",$index));if(!$rows)return false;usort($rows,static fn($a,$b)=>(int)$a->Seq_in_index<=>(int)$b->Seq_in_index);if($unique&&(int)$rows[0]->Non_unique!==0)return false;return array_map(static fn($row)=>$row->Column_name,$rows)===$columns;}
	private static function ensure_capabilities():void{
		$role=get_role('administrator');if(!$role)return;$teacher=get_role('dzn_teacher');
		// Enrolment desk: one read-only surface for the enrolment journey (docs/ENROLMENT-DESK-SPEC-2026-11-23.md).
		if(!$role->has_cap('dzn_use_enrolment_desk'))$role->add_cap('dzn_use_enrolment_desk');
		foreach(array('dzn_teacher','dzn_student')as$deskRestricted){$deskRole=get_role($deskRestricted);if($deskRole&&$deskRole->has_cap('dzn_use_enrolment_desk'))$deskRole->remove_cap('dzn_use_enrolment_desk');}
		// Bootstrap ordering: the base Teacher role must exist before Phase-P/Phase-Q Teacher-specific
		// grant/repair logic runs, otherwise a brand-new installation skips the Teacher claim grants and
		// final verification fails closed on a freshly created role without dzn_submit_own_delivery_claim.
		if(!$teacher){$teacher=add_role('dzn_teacher','Delnavazan Teacher',array('read'=>true));}
		if(!$role->has_cap('dzn_manage_canonical_lesson_delivery')){$role->add_cap('dzn_manage_canonical_lesson_delivery');update_option(self::CAPABILITY_OPTION_O,self::CAPABILITY_VERSION_O,false);}
		// Phase P capabilities are repaired per capability: a partially installed state (for example a
		// missing review-management grant) must never block repair of the remaining grants.
		$phasePMarker=(string)get_option(self::CAPABILITY_OPTION_P);
		$phasePGrants=array('dzn_ingest_canonical_attendance_evidence','dzn_submit_own_attendance_claim','dzn_submit_own_delivery_claim','dzn_manage_canonical_attendance_review','dzn_view_canonical_attendance_review','dzn_manage_canonical_attendance_identity');
		$phasePRepair=false;
		foreach($phasePGrants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$phasePRepair=true;}
		$teacherRole=get_role('dzn_teacher');
		if($teacherRole&&!$teacherRole->has_cap('dzn_submit_own_delivery_claim')){$teacherRole->add_cap('dzn_submit_own_delivery_claim');$phasePRepair=true;}
		// Least privilege: Teachers and Students never hold Phase-P review, adjudication or identity authority.
		foreach(array('dzn_manage_canonical_attendance_review','dzn_view_canonical_attendance_review','dzn_manage_canonical_attendance_identity','dzn_ingest_canonical_attendance_evidence','dzn_submit_own_attendance_claim')as$reserved)if($teacherRole&&$teacherRole->has_cap($reserved)){$teacherRole->remove_cap($reserved);$phasePRepair=true;}
		if($phasePRepair||$phasePMarker!==self::CAPABILITY_VERSION_P)update_option(self::CAPABILITY_OPTION_P,self::CAPABILITY_VERSION_P,false);
		// Phase 2A.2-Q capabilities are repaired per capability; the Teacher role receives only its own
		// bounded match-exception grant and never broad administrative continuation authority.
		$phaseQMarker=(string)get_option(self::CAPABILITY_OPTION_Q);
		$phaseQGrants=array('dzn_manage_canonical_continuation','dzn_view_canonical_continuation');
		$phaseQRepair=false;
		foreach($phaseQGrants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$phaseQRepair=true;}
		$teacherQRole=get_role('dzn_teacher');
		if($teacherQRole&&!$teacherQRole->has_cap('dzn_submit_own_continuation_match_exception')){$teacherQRole->add_cap('dzn_submit_own_continuation_match_exception');$phaseQRepair=true;}
		foreach(array('dzn_manage_canonical_continuation','dzn_view_canonical_continuation')as$reserved)if($teacherQRole&&$teacherQRole->has_cap($reserved)){$teacherQRole->remove_cap($reserved);$phaseQRepair=true;}
		if($phaseQRepair||$phaseQMarker!==self::CAPABILITY_VERSION_Q)update_option(self::CAPABILITY_OPTION_Q,self::CAPABILITY_VERSION_Q,false);
		foreach($phaseQGrants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Canonical continuation capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_Q)!==self::CAPABILITY_VERSION_Q)throw new \RuntimeException('Canonical continuation capability installation failed: version marker');
		if(get_role('dzn_teacher')&&!get_role('dzn_teacher')->has_cap('dzn_submit_own_continuation_match_exception'))throw new \RuntimeException('Canonical continuation capability installation failed: Teacher match-exception grant');
		// Phase 2A.2-R1 commercial capabilities are repaired per capability. Commercial authority is
		// administrative only: no Teacher or Student role holds a commercial capability, and front-end
		// visibility is never security because every command rechecks server-side.
		$phaseR1Marker=(string)get_option(self::CAPABILITY_OPTION_R1);
		$phaseR1Grants=array('dzn_manage_commercial_catalogue','dzn_manage_commercial_promotions','dzn_manage_commercial_adjustments','dzn_issue_commercial_offers','dzn_ingest_commercial_payment_evidence','dzn_bind_commercial_term_funding','dzn_manage_commercial_capacity','dzn_manage_commercial_policies','dzn_manage_commercial_exceptions','dzn_view_commercial_authority');
		$phaseR1Repair=false;
		foreach($phaseR1Grants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$phaseR1Repair=true;}
		$teacherR1Role=get_role('dzn_teacher');
		foreach($phaseR1Grants as$reserved)if($teacherR1Role&&$teacherR1Role->has_cap($reserved)){$teacherR1Role->remove_cap($reserved);$phaseR1Repair=true;}
		if($phaseR1Repair||$phaseR1Marker!==self::CAPABILITY_VERSION_R1)update_option(self::CAPABILITY_OPTION_R1,self::CAPABILITY_VERSION_R1,false);
		foreach($phaseR1Grants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Commercial purchase authority capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_R1)!==self::CAPABILITY_VERSION_R1)throw new \RuntimeException('Commercial purchase authority capability installation failed: version marker');
		$phaseR2Marker=(string)get_option(self::CAPABILITY_OPTION_R2);
		$phaseR2Grants=array('dzn_manage_recurring_enrolments','dzn_manage_renewal_cycles','dzn_manage_collection_intents','dzn_manage_recovery','dzn_manage_refund_reviews','dzn_manage_recurring_protection','dzn_view_recurring_authority');
		$phaseR2Repair=false;
		foreach($phaseR2Grants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$phaseR2Repair=true;}
		$teacherR2Role=get_role('dzn_teacher');
		foreach($phaseR2Grants as$reserved)if($teacherR2Role&&$teacherR2Role->has_cap($reserved)){$teacherR2Role->remove_cap($reserved);$phaseR2Repair=true;}
		if($phaseR2Repair||$phaseR2Marker!==self::CAPABILITY_VERSION_R2)update_option(self::CAPABILITY_OPTION_R2,self::CAPABILITY_VERSION_R2,false);
		foreach($phaseR2Grants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Renewal authority capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_R2)!==self::CAPABILITY_VERSION_R2)throw new \RuntimeException('Renewal authority capability installation failed: version marker');
		// Phase 2A.2-V provider-integration capabilities are repaired per capability. Least privilege
		// (contract §10): an administrator holds all five grants, the Teacher role holds only the ability
		// to connect and view its own calendar connection, and the bounded provider-event ingestion grant
		// is never held by a Teacher or Student role.
		$phaseVMarker=(string)get_option(self::CAPABILITY_OPTION_V);
		$phaseVGrants=array('dzn_connect_own_provider_calendar','dzn_manage_provider_integrations','dzn_dispatch_provider_integrations','dzn_revoke_provider_integrations','dzn_ingest_provider_events','dzn_view_provider_integrations');
		$phaseVRepair=false;
		foreach($phaseVGrants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$phaseVRepair=true;}
		$teacherVRole=get_role('dzn_teacher');
		foreach(array('dzn_connect_own_provider_calendar','dzn_view_provider_integrations')as$capability)if($teacherVRole&&!$teacherVRole->has_cap($capability)){$teacherVRole->add_cap($capability);$phaseVRepair=true;}
		foreach(array('dzn_manage_provider_integrations','dzn_dispatch_provider_integrations','dzn_revoke_provider_integrations','dzn_ingest_provider_events')as$reserved)if($teacherVRole&&$teacherVRole->has_cap($reserved)){$teacherVRole->remove_cap($reserved);$phaseVRepair=true;}
		if($phaseVRepair||$phaseVMarker!==self::CAPABILITY_VERSION_V)update_option(self::CAPABILITY_OPTION_V,self::CAPABILITY_VERSION_V,false);
		foreach($phaseVGrants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Provider integration capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_V)!==self::CAPABILITY_VERSION_V)throw new \RuntimeException('Provider integration capability installation failed: version marker');
		$teacherVCheck=get_role('dzn_teacher');
		if(!$teacherVCheck||!$teacherVCheck->has_cap('dzn_connect_own_provider_calendar')||!$teacherVCheck->has_cap('dzn_view_provider_integrations'))throw new \RuntimeException('Provider integration capability installation failed: Teacher self-connect grant');
		foreach(array('dzn_manage_provider_integrations','dzn_dispatch_provider_integrations','dzn_revoke_provider_integrations','dzn_ingest_provider_events')as$reserved)if($teacherVCheck->has_cap($reserved))throw new \RuntimeException('Provider integration capability installation failed: Teacher least privilege');
		$providerWorker=get_role('dzn_provider_worker');if(!$providerWorker)$providerWorker=add_role('dzn_provider_worker','Delnavazan Provider Worker',array('read'=>true,'dzn_dispatch_provider_integrations'=>true));
		if($providerWorker&&!$providerWorker->has_cap('dzn_dispatch_provider_integrations')){$providerWorker->add_cap('dzn_dispatch_provider_integrations');$phaseVRepair=true;}
		if(!$providerWorker||!$providerWorker->has_cap('dzn_dispatch_provider_integrations'))throw new \RuntimeException('Provider integration capability installation failed: worker dispatch grant');
		foreach(array('manage_options','dzn_manage_provider_integrations','dzn_revoke_provider_integrations','dzn_ingest_provider_events','dzn_connect_own_provider_calendar')as$forbidden)if($providerWorker->has_cap($forbidden)){$providerWorker->remove_cap($forbidden);$phaseVRepair=true;}
		// Phase 2A.2-T payment-execution capabilities are repaired per capability. Payment execution is
		// administrative only: no Teacher or Student role holds one, and the bounded provider-event
		// ingestion grant is never held by a Teacher.
		$phaseTMarker=(string)get_option(self::CAPABILITY_OPTION_T);
		$phaseTGrants=array('dzn_manage_payment_providers','dzn_manage_payment_execution','dzn_ingest_payment_provider_events','dzn_view_payment_execution_authority');
		$phaseTRepair=false;
		foreach($phaseTGrants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$phaseTRepair=true;}
		$teacherTRole=get_role('dzn_teacher');
		foreach($phaseTGrants as$reserved)if($teacherTRole&&$teacherTRole->has_cap($reserved)){$teacherTRole->remove_cap($reserved);$phaseTRepair=true;}
		if($phaseTRepair||$phaseTMarker!==self::CAPABILITY_VERSION_T)update_option(self::CAPABILITY_OPTION_T,self::CAPABILITY_VERSION_T,false);
		foreach($phaseTGrants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Payment execution capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_T)!==self::CAPABILITY_VERSION_T)throw new \RuntimeException('Payment execution capability installation failed: version marker');
		$teacherTCheck=get_role('dzn_teacher');
		foreach($phaseTGrants as$reserved)if($teacherTCheck&&$teacherTCheck->has_cap($reserved))throw new \RuntimeException('Payment execution capability installation failed: Teacher least privilege');
		// The payment event worker is a non-human, single-purpose identity. It is not an
		// administrator and it is never selected automatically: operations creates the user and
		// explicitly records its id after reviewing the role. Repair the role on every upgrade so
		// a legacy or manually widened role cannot remain usable.
		$paymentWorkerCaps=array('read'=>true,'dzn_ingest_payment_provider_events'=>true,'dzn_ingest_commercial_payment_evidence'=>true,'dzn_manage_collection_intents'=>true,'dzn_manage_renewal_cycles'=>true);
		$paymentWorker=get_role('dzn_payment_worker');if(!$paymentWorker)$paymentWorker=add_role('dzn_payment_worker','Delnavazan Payment Worker',$paymentWorkerCaps);
		if(!$paymentWorker)throw new \RuntimeException('Payment worker capability installation failed: role');
		foreach($paymentWorkerCaps as$capability=>$grant)if(!$paymentWorker->has_cap($capability)){$paymentWorker->add_cap($capability);$phaseTRepair=true;}
		foreach(array_keys((array)($paymentWorker->capabilities??array()))as$capability)if(!isset($paymentWorkerCaps[$capability])&&$paymentWorker->has_cap($capability)){$paymentWorker->remove_cap($capability);$phaseTRepair=true;}
		foreach($paymentWorkerCaps as$capability=>$grant)if(!$paymentWorker->has_cap($capability))throw new \RuntimeException('Payment worker capability installation failed: '.$capability);
		$cashMarker=(string)get_option(self::CAPABILITY_OPTION_CASH);$cashGrants=array('dzn_view_cash_ledger','dzn_manage_cash_ledger');$cashRepair=false;
		foreach($cashGrants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$cashRepair=true;}
		foreach(array('dzn_teacher','dzn_student')as$roleName){$reservedRole=get_role($roleName);if(!$reservedRole)continue;foreach($cashGrants as$reserved)if($reservedRole->has_cap($reserved)){$reservedRole->remove_cap($reserved);$cashRepair=true;}}
		if($cashRepair||$cashMarker!==self::CAPABILITY_VERSION_CASH)update_option(self::CAPABILITY_OPTION_CASH,self::CAPABILITY_VERSION_CASH,false);
		foreach($cashGrants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Cashbook authority capability installation failed: '.$capability);
		foreach(array('dzn_teacher','dzn_student')as$roleName){$reservedRole=get_role($roleName);foreach($cashGrants as$reserved)if($reservedRole&&$reservedRole->has_cap($reserved))throw new \RuntimeException('Cashbook authority capability installation failed: least privilege');}
		$phaseWMarker=(string)get_option(self::CAPABILITY_OPTION_W);
		$phaseWGrants=array('dzn_manage_portal_capabilities','dzn_view_portal_capabilities','dzn_view_own_portal_schedule');
		$phaseWRepair=false; foreach($phaseWGrants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$phaseWRepair=true;}
		$teacherWRole=get_role('dzn_teacher'); if($teacherWRole&&!$teacherWRole->has_cap('dzn_view_own_portal_schedule')){$teacherWRole->add_cap('dzn_view_own_portal_schedule');$phaseWRepair=true;}
		foreach(array('dzn_manage_portal_capabilities','dzn_view_portal_capabilities') as$reserved)if($teacherWRole&&$teacherWRole->has_cap($reserved)){$teacherWRole->remove_cap($reserved);$phaseWRepair=true;}
		if($phaseWRepair||$phaseWMarker!==self::CAPABILITY_VERSION_W)update_option(self::CAPABILITY_OPTION_W,self::CAPABILITY_VERSION_W,false);
		foreach($phaseWGrants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Portal capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_W)!==self::CAPABILITY_VERSION_W)throw new \RuntimeException('Portal capability installation failed: version marker');
		if($teacherWRole&&($teacherWRole->has_cap('dzn_manage_portal_capabilities')||$teacherWRole->has_cap('dzn_view_portal_capabilities')))throw new \RuntimeException('Portal capability installation failed: Teacher least privilege');
		// Phase 2A.2-U finance capabilities are repaired per capability. Finance authority is
		// administrator-only: no Teacher role and no Student role holds a Finance capability, and no
		// Teacher-side finance surface of any kind exists (U-D18, contract §14.2).
		$phaseUMarker=(string)get_option(self::CAPABILITY_OPTION_U);
		$phaseUGrants=array('dzn_manage_finance_policies','dzn_manage_teacher_rates','dzn_manage_lesson_payability','dzn_manage_finance_statements','dzn_view_finance_authority');
		$phaseURepair=false;
		foreach($phaseUGrants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$phaseURepair=true;}
		$teacherURole=get_role('dzn_teacher');
		foreach($phaseUGrants as$reserved)if($teacherURole&&$teacherURole->has_cap($reserved)){$teacherURole->remove_cap($reserved);$phaseURepair=true;}
		if($phaseURepair||$phaseUMarker!==self::CAPABILITY_VERSION_U)update_option(self::CAPABILITY_OPTION_U,self::CAPABILITY_VERSION_U,false);
		foreach($phaseUGrants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Finance authority capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_U)!==self::CAPABILITY_VERSION_U)throw new \RuntimeException('Finance authority capability installation failed: version marker');
		$teacherUCheck=get_role('dzn_teacher');
		foreach($phaseUGrants as$reserved)if($teacherUCheck&&$teacherUCheck->has_cap($reserved))throw new \RuntimeException('Finance authority capability installation failed: Teacher least privilege');
		// Phase 2A.2-S notification capabilities are repaired per capability. Notification authority is
		// administrative plus a separate system-actor dispatch grant: no Teacher or Student role ever holds
		// one, and the dispatch grant is never implied by an administrative one.
		$phaseSMarker=(string)get_option(self::CAPABILITY_OPTION_S);
		$phaseSGrants=array('dzn_manage_notification_workflows','dzn_manage_notification_templates','dzn_manage_notifications','dzn_operate_notification_dispatch','dzn_manage_notification_suppressions','dzn_manage_notification_privacy','dzn_view_notification_authority');
		$phaseSRepair=false;
		foreach($phaseSGrants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$phaseSRepair=true;}
		foreach(array('dzn_teacher')as$roleName){$reservedRole=get_role($roleName);if(!$reservedRole)continue;foreach($phaseSGrants as$reserved)if($reservedRole->has_cap($reserved)){$reservedRole->remove_cap($reserved);$phaseSRepair=true;}}
		if($phaseSRepair||$phaseSMarker!==self::CAPABILITY_VERSION_S)update_option(self::CAPABILITY_OPTION_S,self::CAPABILITY_VERSION_S,false);
		foreach($phaseSGrants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Notification authority capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_S)!==self::CAPABILITY_VERSION_S)throw new \RuntimeException('Notification authority capability installation failed: version marker');
		if(!$role->has_cap('dzn_manage_post_intro_automation'))$role->add_cap('dzn_manage_post_intro_automation');
		// Recording/research self-service is a Teacher-owned action only. It grants no capture,
		// provider, export or administrative authority, and fails closed until a notice is published.
		if($teacher&&!$teacher->has_cap('dzn_accept_own_recording_terms'))$teacher->add_cap('dzn_accept_own_recording_terms');
		if(!$teacher||!$teacher->has_cap('dzn_accept_own_recording_terms'))throw new \RuntimeException('Recording decision capability installation failed: Teacher grant');
		// Consent operations are administrative, read/export are separate. No Teacher or Student role
		// receives these capabilities; administrators still cannot fabricate a decision.
		foreach(array('dzn_manage_consent_policies','dzn_view_consent_evidence','dzn_export_consent_evidence')as$cap)if(!$role->has_cap($cap))$role->add_cap($cap);
		foreach(array($teacher,get_role('dzn_student'))as$restrictedRole)if($restrictedRole)foreach(array('dzn_manage_consent_policies','dzn_export_consent_evidence')as$cap)if($restrictedRole->has_cap($cap))$restrictedRole->remove_cap($cap);
		// Recording operations are administrative only. No Teacher or Student role receives a
		// retry, reconcile, legal-hold or status capability; portal playback is principal-bound.
		$recordingMarker=(string)get_option(self::CAPABILITY_OPTION_RECORDING);
		$recordingGrants=array('dzn_manage_recording_operations','dzn_view_recording_operations','dzn_retry_recording_commands','dzn_reconcile_recordings','dzn_manage_recording_legal_hold');
		$recordingRepair=false;
		foreach($recordingGrants as$capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$recordingRepair=true;}
		foreach(array('dzn_teacher','dzn_student')as$recordingRoleName){$recordingRole=get_role($recordingRoleName);if(!$recordingRole)continue;foreach($recordingGrants as$reserved)if($recordingRole->has_cap($reserved)){$recordingRole->remove_cap($reserved);$recordingRepair=true;}}
		if($recordingRepair||$recordingMarker!==self::CAPABILITY_VERSION_RECORDING)update_option(self::CAPABILITY_OPTION_RECORDING,self::CAPABILITY_VERSION_RECORDING,false);
		foreach($recordingGrants as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Recording archive capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_RECORDING)!==self::CAPABILITY_VERSION_RECORDING)throw new \RuntimeException('Recording archive capability installation failed: version marker');
		foreach(array('dzn_teacher','dzn_student')as$recordingRoleName){$recordingRole=get_role($recordingRoleName);if($recordingRole)foreach($recordingGrants as$reserved)if($recordingRole->has_cap($reserved))throw new \RuntimeException('Recording archive capability installation failed: least privilege');}
		// People directory is a read-only, administrator-only surface. The narrow capability
		// is granted to administrators only; the Teacher and Student roles never hold it.
		if(!$role->has_cap('dzn_view_people_directory'))$role->add_cap('dzn_view_people_directory');
		foreach(array('dzn_teacher','dzn_student')as$restrictedPeople){$peopleRole=get_role($restrictedPeople);if($peopleRole&&$peopleRole->has_cap('dzn_view_people_directory'))$peopleRole->remove_cap('dzn_view_people_directory');}
		$configurationMarker=(string)get_option(self::CAPABILITY_OPTION_CONFIGURATION);
		$configurationGrants=array('dzn_view_configuration','dzn_manage_configuration','dzn_publish_configuration');
		$configurationRepair=false;
		// Notification rule engine: administrator-only configuration authority. The narrow
		// write capability is granted to administrators only; Teacher and Student never hold it.
		foreach(array('dzn_manage_notification_rules') as $capability)if(!$role->has_cap($capability))$role->add_cap($capability);
		foreach(array('dzn_teacher','dzn_student') as $ruleEngineRoleName){$ruleEngineRole=get_role($ruleEngineRoleName);if($ruleEngineRole&&$ruleEngineRole->has_cap('dzn_manage_notification_rules'))$ruleEngineRole->remove_cap('dzn_manage_notification_rules');}
		// Dedicated teacher-statement disbursement authority: separates recording/reversing an
		// external teacher payment from broad payment execution/refund/transfer capabilities.
		// Administrator-only; Teacher and Student roles never hold it.
		if(!$role->has_cap('dzn_manage_teacher_statement_disbursements'))$role->add_cap('dzn_manage_teacher_statement_disbursements');
		foreach(array('dzn_teacher','dzn_student') as $disbursementRoleName){$disbursementRole=get_role($disbursementRoleName);if($disbursementRole&&$disbursementRole->has_cap('dzn_manage_teacher_statement_disbursements'))$disbursementRole->remove_cap('dzn_manage_teacher_statement_disbursements');}
		if(!$role->has_cap('dzn_manage_teacher_statement_disbursements'))throw new \RuntimeException('Teacher statement disbursement capability installation failed');
		foreach(array('dzn_teacher','dzn_student') as $disbursementRoleName){$disbursementRole=get_role($disbursementRoleName);if($disbursementRole&&$disbursementRole->has_cap('dzn_manage_teacher_statement_disbursements'))throw new \RuntimeException('Teacher statement disbursement capability installation failed: least privilege');}
		foreach($configurationGrants as $capability)if(!$role->has_cap($capability)){$role->add_cap($capability);$configurationRepair=true;}
		foreach(array('dzn_teacher','dzn_student') as $configurationRoleName){$configurationRole=get_role($configurationRoleName);if(!$configurationRole)continue;foreach($configurationGrants as $reserved)if($configurationRole->has_cap($reserved)){$configurationRole->remove_cap($reserved);$configurationRepair=true;}}
		if($configurationRepair||$configurationMarker!==self::CAPABILITY_VERSION_CONFIGURATION)update_option(self::CAPABILITY_OPTION_CONFIGURATION,self::CAPABILITY_VERSION_CONFIGURATION,false);
		foreach($configurationGrants as $capability)if(!$role->has_cap($capability))throw new \RuntimeException('Configuration capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_CONFIGURATION)!==self::CAPABILITY_VERSION_CONFIGURATION)throw new \RuntimeException('Configuration capability installation failed: version marker');
		foreach(array('dzn_teacher','dzn_student') as $configurationRoleName){$configurationRole=get_role($configurationRoleName);if($configurationRole)foreach($configurationGrants as $reserved)if($configurationRole->has_cap($reserved))throw new \RuntimeException('Configuration capability installation failed: least privilege');}
		$markerCurrent=(string)get_option(self::CAPABILITY_OPTION)===self::CAPABILITY_VERSION;
		if($markerCurrent&&(string)get_option(self::CAPABILITY_OPTION_CONFIGURATION)===self::CAPABILITY_VERSION_CONFIGURATION&&$role->has_cap('dzn_view_configuration')&&$role->has_cap('dzn_manage_configuration')&&$role->has_cap('dzn_publish_configuration')&&$role->has_cap('dzn_issue_student_account_claims')&&$teacher&&$teacher->has_cap('dzn_record_own_availability_assent')&&$teacher->has_cap('dzn_accept_own_teacher_assignments')&&$role->has_cap('dzn_manage_terms')&&$role->has_cap('dzn_manage_canonical_terms')&&$role->has_cap('dzn_manage_canonical_enrolment_lifecycle')&&$role->has_cap('dzn_manage_canonical_lessons')&&$role->has_cap('dzn_manage_canonical_lesson_schedules')&&$role->has_cap('dzn_override_canonical_lesson_schedule_availability')&&$role->has_cap('dzn_manage_teacher_statement_disbursements')&&$role->has_cap('dzn_prepare_booking_request_matches')&&$role->has_cap('dzn_manage_booking_request_coordination')&&$role->has_cap('dzn_manage_teacher_availability_assent')&&$role->has_cap('dzn_issue_booking_request_proposals')&&$role->has_cap('dzn_record_booking_request_provisional_acceptance')&&$role->has_cap('dzn_resolve_booking_request_student_identity')&&$role->has_cap('dzn_manage_student_acceptance_authority')&&$role->has_cap('dzn_view_student_acceptance_eligibility')&&$role->has_cap('dzn_finalize_service_arrangements')&&$role->has_cap('dzn_convert_service_arrangements_to_enrolments')&&$role->has_cap('dzn_manage_teacher_assignments')&&$role->has_cap('dzn_create_direct_enrolments')&&$role->has_cap('dzn_manage_notification_rules'))return;
		foreach(array('dzn_manage_platform','dzn_issue_student_account_claims','dzn_manage_students','dzn_manage_teachers','dzn_manage_courses','dzn_manage_enrolments','dzn_manage_terms','dzn_manage_lessons','dzn_manage_exceptions','dzn_view_diagnostics','dzn_manage_onboarding','dzn_issue_teacher_invitations','dzn_revoke_teacher_invitations','dzn_view_onboarding_audit','dzn_relink_teacher_principal','dzn_manage_teaching_eligibility','dzn_manage_teacher_availability','dzn_view_booking_requests','dzn_review_booking_request_duplicates','dzn_erase_booking_request_pii','dzn_prepare_booking_request_matches','dzn_manage_booking_request_coordination','dzn_manage_teacher_availability_assent','dzn_issue_booking_request_proposals','dzn_record_booking_request_provisional_acceptance','dzn_resolve_booking_request_student_identity','dzn_manage_student_acceptance_authority','dzn_view_student_acceptance_eligibility','dzn_finalize_service_arrangements','dzn_convert_service_arrangements_to_enrolments','dzn_manage_teacher_assignments','dzn_create_direct_enrolments','dzn_manage_canonical_terms','dzn_manage_canonical_enrolment_lifecycle','dzn_manage_canonical_lessons','dzn_manage_canonical_lesson_schedules','dzn_override_canonical_lesson_schedule_availability')as$cap)$role->add_cap($cap);
		if($teacher){$teacher->add_cap('dzn_record_own_availability_assent');$teacher->add_cap('dzn_accept_own_teacher_assignments');}
		if(!$role->has_cap('dzn_issue_student_account_claims')||!$role->has_cap('dzn_manage_terms')||!$role->has_cap('dzn_prepare_booking_request_matches')||!$role->has_cap('dzn_manage_booking_request_coordination')||!$role->has_cap('dzn_manage_teacher_availability_assent')||!$role->has_cap('dzn_issue_booking_request_proposals')||!$role->has_cap('dzn_record_booking_request_provisional_acceptance')||!$role->has_cap('dzn_resolve_booking_request_student_identity')||!$role->has_cap('dzn_manage_student_acceptance_authority')||!$role->has_cap('dzn_view_student_acceptance_eligibility')||!$role->has_cap('dzn_finalize_service_arrangements')||!$role->has_cap('dzn_convert_service_arrangements_to_enrolments')||!$role->has_cap('dzn_manage_teacher_assignments')||!$role->has_cap('dzn_create_direct_enrolments')||!$role->has_cap('dzn_manage_canonical_terms')||!$role->has_cap('dzn_manage_canonical_enrolment_lifecycle')||!$role->has_cap('dzn_manage_canonical_lessons')||!$role->has_cap('dzn_manage_canonical_lesson_schedules')||!$role->has_cap('dzn_override_canonical_lesson_schedule_availability')||!$teacher||!$teacher->has_cap('dzn_record_own_availability_assent')||!$teacher->has_cap('dzn_accept_own_teacher_assignments'))throw new \RuntimeException('Canonical Lesson authority capability installation failed');
		update_option(self::CAPABILITY_OPTION,self::CAPABILITY_VERSION,false);
		if(!$role->has_cap('dzn_manage_canonical_lesson_delivery')||(string)get_option(self::CAPABILITY_OPTION_O)!==self::CAPABILITY_VERSION_O)throw new \RuntimeException('Canonical Lesson delivery capability installation failed');
		foreach(array('dzn_ingest_canonical_attendance_evidence','dzn_submit_own_attendance_claim','dzn_submit_own_delivery_claim','dzn_manage_canonical_attendance_review','dzn_view_canonical_attendance_review','dzn_manage_canonical_attendance_identity')as$capability)if(!$role->has_cap($capability))throw new \RuntimeException('Canonical attendance intake capability installation failed: '.$capability);
		if((string)get_option(self::CAPABILITY_OPTION_P)!==self::CAPABILITY_VERSION_P)throw new \RuntimeException('Canonical attendance intake capability installation failed: version marker');
		if(get_role('dzn_teacher')&&!get_role('dzn_teacher')->has_cap('dzn_submit_own_delivery_claim'))throw new \RuntimeException('Canonical attendance intake capability installation failed: Teacher claim grant');
	}
	/** Phase 2A.2-N: canonical Lesson scheduling, Teacher occupancy and digest-only command evidence. */
	private static function install_canonical_lesson_schedule_authority():void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}teacher_schedule_roots (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY teacher(teacher_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_lesson_schedule_versions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,version_number smallint unsigned NOT NULL,applicable_slot tinyint unsigned NULL,enrolment_id bigint unsigned NOT NULL,term_id bigint unsigned NOT NULL,teacher_assignment_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,starts_at_utc datetime NOT NULL,ends_at_utc datetime NOT NULL,duration_minutes smallint unsigned NOT NULL,buffer_minutes smallint unsigned NOT NULL,duration_source varchar(24) NOT NULL,occupied_ends_at_utc datetime NOT NULL,schedule_timezone varchar(64) NOT NULL,local_wall_date date NOT NULL,local_wall_time time NOT NULL,availability_basis varchar(24) NOT NULL,override_reason_code varchar(64) NULL,override_evidence_channel varchar(32) NULL,override_evidence_reference_digest char(64) NULL,override_evidence_at datetime NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,superseded_at datetime NULL,superseded_by_version_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY lesson_version(lesson_id,version_number),UNIQUE KEY lesson_applicable(lesson_id,applicable_slot),KEY teacher_occupancy(teacher_id,starts_at_utc,occupied_ends_at_utc),KEY enrolment_applicable(enrolment_id,applicable_slot),KEY term_applicable(term_id,applicable_slot)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_lesson_schedule_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(24) NOT NULL,from_schedule_version_id bigint unsigned NULL,to_schedule_version_id bigint unsigned NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY lesson_sequence(lesson_id,event_sequence),KEY lesson_event(lesson_id,event_type)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_lesson_schedule_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(24) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,lesson_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NOT NULL,term_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,expected_assignment_id bigint unsigned NULL,caller_expected_assignment_id bigint unsigned NULL,expected_schedule_version_id bigint unsigned NULL,expected_lesson_state varchar(24) NOT NULL,duration_override smallint unsigned NULL,starts_at_utc datetime NULL,ends_at_utc datetime NULL,occupied_ends_at_utc datetime NULL,duration_minutes smallint unsigned NULL,buffer_minutes smallint unsigned NULL,duration_source varchar(24) NULL,schedule_timezone varchar(64) NULL,local_wall_date date NULL,local_wall_time time NULL,availability_override tinyint(1) NOT NULL DEFAULT 0,availability_basis varchar(24) NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,override_reason_code varchar(64) NULL,override_evidence_channel varchar(32) NULL,override_evidence_reference_digest char(64) NULL,override_evidence_at datetime NULL,result_schedule_version_id bigint unsigned NULL,result_event_id bigint unsigned NOT NULL,result_state varchar(24) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY lesson_operation(lesson_id,operation),KEY teacher_operation(teacher_id,operation),KEY result_version(result_schedule_version_id)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); }
		if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed');
		// Serialization anchors only: they hold no availability, capacity or authority state.
		$now = gmdate('Y-m-d H:i:s');
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$p}teacher_schedule_roots(teacher_id,created_at,created_by) SELECT id,%s,0 FROM {$p}teachers", $now ) ) === false ) throw new \RuntimeException('Migration operation failed');
	}
	/** Phase 2A.2-O: canonical Lesson delivery/attendance outcomes, append-only supersession and digest-only command evidence. */
	private static function install_canonical_lesson_delivery_attendance_authority():void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate(); $lessons = $p . 'lessons';
		$tables = array(
			"CREATE TABLE {$p}canonical_lesson_delivery_outcomes (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,outcome_sequence int unsigned NOT NULL,applicable_slot tinyint unsigned NULL,enrolment_id bigint unsigned NOT NULL,term_id bigint unsigned NOT NULL,teacher_assignment_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,outcome_code varchar(32) NOT NULL,delivery_state varchar(24) NOT NULL,attendance_state varchar(24) NOT NULL,remedy_class varchar(24) NOT NULL,occurrence_attempted tinyint(1) NOT NULL,schedule_version_id bigint unsigned NOT NULL,occurrence_starts_at_utc datetime NOT NULL,occurrence_ends_at_utc datetime NOT NULL,reconciles_completion_event_id bigint unsigned NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,superseded_at datetime NULL,superseded_by_outcome_id bigint unsigned NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY lesson_outcome_sequence(lesson_id,outcome_sequence),UNIQUE KEY lesson_applicable_outcome(lesson_id,applicable_slot),KEY lesson_outcome_code(lesson_id,outcome_code),KEY term_remedy(term_id,remedy_class,applicable_slot)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_lesson_delivery_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,lesson_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NOT NULL,term_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,expected_lesson_state varchar(24) NULL,expected_outcome_id bigint unsigned NULL,schedule_version_id bigint unsigned NULL,reconciles_completion_event_id bigint unsigned NULL,outcome_code varchar(32) NOT NULL,delivery_state varchar(24) NOT NULL,attendance_state varchar(24) NOT NULL,remedy_class varchar(24) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,supersedes_outcome_id bigint unsigned NULL,result_outcome_id bigint unsigned NOT NULL,result_state varchar(24) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY lesson_operation(lesson_id,operation),KEY result_outcome(result_outcome_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_academy_obligations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,source_lesson_id bigint unsigned NOT NULL,source_kind varchar(32) NOT NULL,source_outcome_id bigint unsigned NULL,source_event_id bigint unsigned NULL,enrolment_id bigint unsigned NOT NULL,term_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,teacher_assignment_id bigint unsigned NULL,schedule_version_id bigint unsigned NULL,occurrence_starts_at_utc datetime NULL,occurrence_ends_at_utc datetime NULL,state varchar(24) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY source_lesson(source_lesson_id),KEY term_state(term_id,state),KEY enrolment_state(enrolment_id,state)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); }
		if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed');
	}

	/** Fail closed unless the canonical delivery/attendance storage is exactly as designed. */
	private static function verify_canonical_lesson_delivery_authority_schema():void {
		global $wpdb; $p = $wpdb->prefix . 'dzn_'; $lessons = $p . 'lessons';
		$spec = array(
			'canonical_lesson_delivery_outcomes' => array('lesson_id','outcome_sequence','applicable_slot','enrolment_id','term_id','teacher_assignment_id','teacher_id','outcome_code','delivery_state','attendance_state','remedy_class','occurrence_attempted','schedule_version_id','occurrence_starts_at_utc','occurrence_ends_at_utc','reconciles_completion_event_id','reason_code','evidence_channel','evidence_reference_digest','evidence_at','superseded_at','superseded_by_outcome_id','recorded_at','recorded_by'),
			'canonical_lesson_delivery_commands' => array('command_domain','operation','command_key_digest','command_payload_digest','lesson_id','expected_lesson_state','expected_outcome_id','schedule_version_id','reconciles_completion_event_id','outcome_code','delivery_state','attendance_state','remedy_class','supersedes_outcome_id','result_outcome_id','result_state'),
			'canonical_academy_obligations' => array('source_lesson_id','source_kind','source_outcome_id','source_event_id','enrolment_id','term_id','student_id','course_id','teacher_id','state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','recorded_at','recorded_by'),
		);
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) );
			if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: delivery storage must use InnoDB');
			foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
		}
		foreach ( array( array('canonical_lesson_delivery_outcomes','lesson_outcome_sequence',true), array('canonical_lesson_delivery_outcomes','lesson_applicable_outcome',true), array('canonical_lesson_delivery_outcomes','term_remedy',false), array('canonical_lesson_delivery_commands','command_key_digest',true), array('canonical_academy_obligations','source_lesson',true), array('canonical_academy_obligations','term_state',false) ) as $index ) if ( ! self::has_index( $p.$index[0], $index[1], $index[2] ) ) throw new \RuntimeException('Migration verification failed: delivery index '.$index[1]);
		if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_lesson_delivery_outcomes LIKE 'updated_at'") ) throw new \RuntimeException('Migration verification failed: delivery evidence must stay immutable');
		if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_lesson_delivery_commands LIKE 'updated_at'") ) throw new \RuntimeException('Migration verification failed: delivery command evidence must stay immutable');
		$digest = $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_lesson_delivery_commands LIKE 'command_key_digest'");
		if ( ! $digest || $digest->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: delivery command digest');
		$remedy = $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_lesson_delivery_outcomes LIKE 'remedy_class'");
		if ( ! $remedy || $remedy->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: delivery remedy classification');
		$bound = $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_lesson_delivery_outcomes LIKE 'schedule_version_id'");
		if ( ! $bound || $bound->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: delivery schedule-version binding');
		$ended = $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_lesson_delivery_outcomes LIKE 'occurrence_ends_at_utc'");
		if ( ! $ended || $ended->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: delivery occurrence end anchor');
		$obligation = $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_academy_obligations LIKE 'source_lesson_id'");
		if ( ! $obligation || $obligation->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: academy obligation source binding');
		if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_academy_obligations LIKE 'updated_at'") ) throw new \RuntimeException('Migration verification failed: academy obligation evidence must stay immutable');
		if ( ! $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_lesson_delivery_outcomes LIKE 'occurrence_starts_at_utc'") ) throw new \RuntimeException('Migration verification failed: delivery occurrence anchor');
	}
	/** Phase 2A.2-P: canonical attendance intake, provider-neutral evidence, review decisions and prospective cutover policy. */
	private static function install_canonical_attendance_intake_authority():void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}canonical_attendance_cutover_policies (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,policy_version varchar(48) NOT NULL,cutover_utc datetime NOT NULL,rule_version varchar(48) NOT NULL,threshold_seconds int unsigned NOT NULL,pre_grace_seconds int unsigned NOT NULL,post_grace_seconds int unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY cutover_instant(cutover_utc)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_attendance_cases (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,schedule_version_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NOT NULL,term_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,teacher_assignment_id bigint unsigned NOT NULL,occurrence_start_utc datetime NOT NULL,occurrence_end_utc datetime NOT NULL,window_end_utc datetime NOT NULL,rule_version varchar(48) NOT NULL,cutover_policy_id bigint unsigned NOT NULL,state varchar(32) NOT NULL,case_version int unsigned NOT NULL,latest_decision_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY case_occurrence(lesson_id,schedule_version_id),KEY term_state(term_id,state),KEY lesson_state(lesson_id,state),KEY case_policy(cutover_policy_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_attendance_participant_mappings (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,provider_code varchar(32) NOT NULL,provider_account_digest char(64) NOT NULL,participant_role varchar(16) NOT NULL,participant_id bigint unsigned NOT NULL,state varchar(16) NOT NULL,provenance_digest char(64) NOT NULL,evidence_reference_digest char(64) NOT NULL,verified_at datetime NOT NULL,revoked_at datetime NULL,mapping_version int unsigned NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY provider_identity(provider_code,provider_account_digest,participant_role,participant_id),KEY provider_lookup(provider_code,provider_account_digest,participant_role,state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_attendance_conflicts (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,case_id bigint unsigned NOT NULL,lesson_id bigint unsigned NOT NULL,schedule_version_id bigint unsigned NOT NULL,provider_code varchar(32) NOT NULL,provider_event_key_digest char(64) NOT NULL,conflict_kind varchar(32) NOT NULL,existing_evidence_id bigint unsigned NULL,incoming_payload_digest char(64) NULL,incoming_reference_digest char(64) NOT NULL,detected_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY case_conflict(case_id,conflict_kind),KEY event_conflict(provider_event_key_digest)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_attendance_evidence (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,case_id bigint unsigned NOT NULL,lesson_id bigint unsigned NOT NULL,schedule_version_id bigint unsigned NOT NULL,source_kind varchar(24) NOT NULL,evidence_kind varchar(32) NOT NULL,provider_code varchar(32) NULL,provider_account_digest char(64) NULL,provider_session_digest char(64) NULL,provider_event_key_digest char(64) NULL,provider_payload_digest char(64) NULL,participant_role varchar(16) NULL,participant_identity_state varchar(16) NULL,resolved_student_id bigint unsigned NULL,resolved_teacher_id bigint unsigned NULL,verification_state varchar(16) NULL,join_at_utc datetime NULL,leave_at_utc datetime NULL,observed_at datetime NOT NULL,received_at datetime NOT NULL,provenance_digest char(64) NULL,reason_code varchar(64) NOT NULL,evidence_reference_digest char(64) NOT NULL,attribution varchar(32) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY provider_event_key_digest(provider_event_key_digest),KEY case_evidence(case_id,id),KEY lesson_evidence(lesson_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_attendance_decisions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,case_id bigint unsigned NOT NULL,decision_sequence int unsigned NOT NULL,decision_kind varchar(32) NOT NULL,state_after varchar(32) NOT NULL,rule_version varchar(48) NOT NULL,threshold_seconds int unsigned NULL,qualifying_overlap_seconds int unsigned NULL,decision_basis varchar(48) NULL,result_outcome_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY decision_sequence(case_id,decision_sequence),KEY case_kind(case_id,decision_kind)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_attendance_case_anomalies (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,case_id bigint unsigned NOT NULL,code varchar(48) NOT NULL,decision_id bigint unsigned NULL,raised_at datetime NOT NULL,raised_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY case_code(case_id,code),KEY decision(decision_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_attendance_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,case_id bigint unsigned NULL,lesson_id bigint unsigned NULL,schedule_version_id bigint unsigned NULL,subject_id bigint unsigned NULL,expected_case_version int unsigned NULL,result_evidence_id bigint unsigned NULL,result_decision_id bigint unsigned NULL,result_state varchar(32) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY case_operation(case_id,operation),KEY lesson_operation(lesson_id,operation),KEY subject_operation(subject_id,operation)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); }
		if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed');
	}

	/** Fail closed unless the canonical attendance intake storage is exactly as designed. */
	private static function verify_canonical_attendance_intake_schema():void {
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$spec = array(
			'canonical_attendance_cutover_policies' => array('uid','policy_version','cutover_utc','rule_version','threshold_seconds','pre_grace_seconds','post_grace_seconds','created_at','created_by'),
			'canonical_attendance_cases' => array('uid','lesson_id','schedule_version_id','enrolment_id','term_id','student_id','teacher_id','teacher_assignment_id','occurrence_start_utc','occurrence_end_utc','window_end_utc','rule_version','cutover_policy_id','state','case_version','latest_decision_id','created_at','created_by','updated_at','updated_by'),
			'canonical_attendance_participant_mappings' => array('uid','provider_code','provider_account_digest','participant_role','participant_id','state','provenance_digest','evidence_reference_digest','verified_at','revoked_at','mapping_version','recorded_at','recorded_by','updated_at','updated_by'),
			'canonical_attendance_conflicts' => array('uid','case_id','lesson_id','schedule_version_id','provider_code','provider_event_key_digest','conflict_kind','existing_evidence_id','incoming_payload_digest','incoming_reference_digest','detected_at','created_at','created_by'),
			'canonical_attendance_evidence' => array('uid','case_id','lesson_id','schedule_version_id','source_kind','evidence_kind','provider_code','provider_account_digest','provider_session_digest','provider_event_key_digest','provider_payload_digest','participant_role','participant_identity_state','resolved_student_id','resolved_teacher_id','verification_state','join_at_utc','leave_at_utc','observed_at','received_at','provenance_digest','reason_code','evidence_reference_digest','attribution','created_at','created_by'),
			'canonical_attendance_decisions' => array('uid','case_id','decision_sequence','decision_kind','state_after','rule_version','threshold_seconds','qualifying_overlap_seconds','decision_basis','result_outcome_id','created_at','created_by'),
			'canonical_attendance_case_anomalies' => array('uid','case_id','code','decision_id','raised_at','raised_by'),
			'canonical_attendance_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','case_id','lesson_id','schedule_version_id','subject_id','expected_case_version','result_evidence_id','result_decision_id','result_state','created_at','created_by'),
		);
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) );
			if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: attendance intake storage must use InnoDB');
			foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			if ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '%google%'" ) ) throw new \RuntimeException('Migration verification failed: attendance intake storage must stay provider-neutral');
		}
		foreach ( array( array('canonical_attendance_cases','case_occurrence',true), array('canonical_attendance_evidence','provider_event_key_digest',true), array('canonical_attendance_decisions','decision_sequence',true), array('canonical_attendance_commands','command_key_digest',true), array('canonical_attendance_case_anomalies','case_code',false), array('canonical_attendance_participant_mappings','provider_identity',true), array('canonical_attendance_participant_mappings','provider_lookup',false), array('canonical_attendance_conflicts','event_conflict',false), array('canonical_attendance_cutover_policies','cutover_instant',true) ) as $index ) if ( ! self::has_index( $p.$index[0], $index[1], $index[2] ) ) throw new \RuntimeException('Migration verification failed: attendance intake index '.$index[1]);
		foreach ( array('canonical_attendance_evidence','canonical_attendance_decisions','canonical_attendance_case_anomalies','canonical_attendance_commands','canonical_attendance_cutover_policies','canonical_attendance_conflicts') as $table ) if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE 'updated_at'") ) throw new \RuntimeException('Migration verification failed: attendance intake evidence must be append-only: '.$table);
		foreach ( array( array('canonical_attendance_evidence','evidence_reference_digest'), array('canonical_attendance_evidence','provider_event_key_digest'), array('canonical_attendance_commands','command_key_digest'), array('canonical_attendance_commands','command_payload_digest'), array('canonical_attendance_participant_mappings','provider_account_digest'), array('canonical_attendance_participant_mappings','provenance_digest'), array('canonical_attendance_conflicts','provider_event_key_digest'), array('canonical_attendance_conflicts','incoming_reference_digest') ) as $shape ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");
			if ( ! $row || strtolower( $row->Type ) !== 'char(64)' ) throw new \RuntimeException('Migration verification failed: attendance intake digest structure '.$shape[1]);
		}
		$threshold = $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_attendance_cutover_policies LIKE 'threshold_seconds'");
		if ( ! $threshold || $threshold->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: attendance threshold column');
		$state = $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_attendance_cases LIKE 'state'");
		if ( ! $state || $state->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: attendance case state column');
		$policy = $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_attendance_cases LIKE 'cutover_policy_id'");
		if ( ! $policy || $policy->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: attendance case cutover-policy binding');
		foreach ( array( array('canonical_attendance_participant_mappings','state'), array('canonical_attendance_participant_mappings','participant_id'), array('canonical_attendance_participant_mappings','provider_account_digest'), array('canonical_attendance_conflicts','conflict_kind') ) as $required ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$required[0]} LIKE '{$required[1]}'");
			if ( ! $row || $row->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: attendance intake column '.$required[0].'.'.$required[1]);
		}
	}
	/** Phase 2A.2-Q: post-intro continuation decision, bounded pre-payment slot reservation and admin intervention. */
	private static function install_canonical_continuation_authority():void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}canonical_continuation_cases (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,intro_lesson_id bigint unsigned NOT NULL,intro_schedule_version_id bigint unsigned NOT NULL,intro_starts_at_utc datetime NOT NULL,intro_ends_at_utc datetime NOT NULL,intro_timezone varchar(64) NOT NULL,intro_local_wall_date date NOT NULL,intro_local_wall_time time NOT NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NULL,teacher_assignment_id bigint unsigned NULL,accepted_service_arrangement_id bigint unsigned NULL,rule_version varchar(48) NOT NULL,current_decision varchar(32) NOT NULL,decision_at datetime NULL,case_version int unsigned NOT NULL,latest_decision_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY intro_lesson(intro_lesson_id),KEY teacher_decision(teacher_id,current_decision),KEY student_case(student_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_continuation_decisions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,continuation_case_id bigint unsigned NOT NULL,decision_sequence int unsigned NOT NULL,decision varchar(32) NOT NULL,source varchar(16) NOT NULL,actor_basis varchar(32) NOT NULL,actor_user_id bigint unsigned NOT NULL,principal_link_id bigint unsigned NULL,guardian_grant_id bigint unsigned NULL,feedback_reason varchar(32) NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY decision_sequence(continuation_case_id,decision_sequence),KEY case_decision(continuation_case_id,decision)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_continuation_reservations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,continuation_case_id bigint unsigned NOT NULL,decision_id bigint unsigned NOT NULL,slot_authority_id bigint unsigned NULL,teacher_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,source_intro_lesson_id bigint unsigned NOT NULL,source_intro_schedule_version_id bigint unsigned NOT NULL,starts_at_utc datetime NOT NULL,ends_at_utc datetime NOT NULL,occupied_ends_at_utc datetime NOT NULL,duration_minutes smallint unsigned NOT NULL,buffer_minutes smallint unsigned NOT NULL,schedule_timezone varchar(64) NOT NULL,local_wall_date date NOT NULL,local_wall_time time NOT NULL,reserved_at datetime NOT NULL,expires_at datetime NOT NULL,state varchar(16) NOT NULL,conflict_detail varchar(500) NULL,rule_version varchar(48) NOT NULL,reservation_version int unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY continuation_case(continuation_case_id),KEY capacity(teacher_id,state,starts_at_utc,occupied_ends_at_utc)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_continuation_slot_authorities (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,intro_lesson_id bigint unsigned NOT NULL,intro_schedule_version_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,schedule_timezone varchar(64) NOT NULL,local_wall_date date NOT NULL,local_wall_time time NOT NULL,starts_at_utc datetime NOT NULL,ends_at_utc datetime NOT NULL,occupied_ends_at_utc datetime NOT NULL,duration_minutes smallint unsigned NOT NULL,buffer_minutes smallint unsigned NOT NULL,authority_basis varchar(32) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,rule_version varchar(48) NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY intro_lesson(intro_lesson_id),KEY teacher_slot(teacher_id,starts_at_utc)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_continuation_interventions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,continuation_case_id bigint unsigned NOT NULL,decision_id bigint unsigned NOT NULL,reason_code varchar(48) NOT NULL,state varchar(16) NOT NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,intro_lesson_id bigint unsigned NOT NULL,raised_at datetime NOT NULL,raised_by bigint unsigned NOT NULL,resolved_at datetime NULL,resolved_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY case_reason_sequence(continuation_case_id,reason_code),KEY case_state(continuation_case_id,state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}canonical_continuation_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,continuation_case_id bigint unsigned NULL,intro_lesson_id bigint unsigned NULL,student_id bigint unsigned NULL,teacher_id bigint unsigned NULL,result_decision_id bigint unsigned NULL,result_reservation_id bigint unsigned NULL,result_intervention_id bigint unsigned NULL,result_slot_authority_id bigint unsigned NULL,result_state varchar(32) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY case_operation(continuation_case_id,operation),KEY lesson_operation(intro_lesson_id,operation)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); }
		if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed');
	}

	/** Fail closed unless the Phase-Q continuation storage is exactly as designed. */
	private static function verify_canonical_continuation_schema():void {
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$spec = array(
			'canonical_continuation_cases' => array('uid','intro_lesson_id','intro_schedule_version_id','intro_starts_at_utc','intro_ends_at_utc','intro_timezone','intro_local_wall_date','intro_local_wall_time','student_id','teacher_id','course_id','enrolment_id','teacher_assignment_id','accepted_service_arrangement_id','rule_version','current_decision','decision_at','case_version','latest_decision_id','created_at','created_by','updated_at','updated_by'),
			'canonical_continuation_decisions' => array('uid','continuation_case_id','decision_sequence','decision','source','actor_basis','actor_user_id','principal_link_id','guardian_grant_id','feedback_reason','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','created_at','created_by'),
			'canonical_continuation_reservations' => array('uid','continuation_case_id','decision_id','slot_authority_id','teacher_id','student_id','course_id','source_intro_lesson_id','source_intro_schedule_version_id','starts_at_utc','ends_at_utc','occupied_ends_at_utc','duration_minutes','buffer_minutes','schedule_timezone','local_wall_date','local_wall_time','reserved_at','expires_at','state','rule_version','reservation_version','created_at','created_by','updated_at','updated_by'),
			'canonical_continuation_slot_authorities' => array('uid','intro_lesson_id','intro_schedule_version_id','student_id','teacher_id','course_id','schedule_timezone','local_wall_date','local_wall_time','starts_at_utc','ends_at_utc','occupied_ends_at_utc','duration_minutes','buffer_minutes','authority_basis','reason_code','evidence_channel','evidence_reference_digest','evidence_at','rule_version','recorded_at','recorded_by'),
			'canonical_continuation_interventions' => array('uid','continuation_case_id','decision_id','reason_code','state','resolved_at','resolved_by','student_id','teacher_id','intro_lesson_id','raised_at','raised_by'),
			'canonical_continuation_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','continuation_case_id','intro_lesson_id','student_id','teacher_id','result_decision_id','result_reservation_id','result_intervention_id','result_slot_authority_id','result_state','created_at','created_by'),
		);
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) );
			if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: continuation storage must use InnoDB');
			foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			if ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '%google%'" ) ) throw new \RuntimeException('Migration verification failed: continuation storage must stay provider-neutral');
		}
		foreach ( array( array('canonical_continuation_cases','intro_lesson',true), array('canonical_continuation_decisions','decision_sequence',true), array('canonical_continuation_reservations','continuation_case',true), array('canonical_continuation_interventions','case_reason_sequence',true), array('canonical_continuation_commands','command_key_digest',true), array('canonical_continuation_reservations','capacity',false), array('canonical_continuation_slot_authorities','intro_lesson',true), array('canonical_continuation_slot_authorities','teacher_slot',false) ) as $index ) if ( ! self::has_index( $p.$index[0], $index[1], $index[2] ) ) throw new \RuntimeException('Migration verification failed: continuation index '.$index[1]);
		foreach ( array('canonical_continuation_decisions','canonical_continuation_interventions','canonical_continuation_commands','canonical_continuation_slot_authorities') as $table ) if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE 'updated_at'") ) throw new \RuntimeException('Migration verification failed: continuation evidence must be append-only: '.$table);
		foreach ( array( array('canonical_continuation_decisions','evidence_reference_digest'), array('canonical_continuation_commands','command_key_digest'), array('canonical_continuation_commands','command_payload_digest'), array('canonical_continuation_slot_authorities','evidence_reference_digest') ) as $shape ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");
			if ( ! $row || strtolower( $row->Type ) !== 'char(64)' ) throw new \RuntimeException('Migration verification failed: continuation digest structure '.$shape[1]);
		}
		foreach ( array( array('canonical_continuation_reservations','expires_at'), array('canonical_continuation_reservations','state'), array('canonical_continuation_cases','current_decision'), array('canonical_continuation_decisions','decision'), array('canonical_continuation_interventions','reason_code'), array('canonical_continuation_slot_authorities','authority_basis'), array('canonical_continuation_slot_authorities','starts_at_utc'), array('canonical_continuation_slot_authorities','local_wall_date') ) as $required ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$required[0]} LIKE '{$required[1]}'");
			if ( ! $row || $row->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: continuation column '.$required[0].'.'.$required[1]);
		}
		if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}canonical_continuation_cases LIKE 'payment_state'") ) throw new \RuntimeException('Migration verification failed: Phase Q must not own payment authority');
	}
	private static function verify_canonical_lesson_schedule_authority_schema():void {
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$tables = array(
			'teacher_schedule_roots' => array('teacher_id','created_at','created_by'),
			'canonical_lesson_schedule_versions' => array('uid','lesson_id','version_number','applicable_slot','enrolment_id','term_id','teacher_assignment_id','teacher_id','starts_at_utc','ends_at_utc','duration_minutes','buffer_minutes','duration_source','occupied_ends_at_utc','schedule_timezone','local_wall_date','local_wall_time','availability_basis','override_reason_code','override_evidence_channel','override_evidence_reference_digest','override_evidence_at','reason_code','evidence_channel','evidence_reference_digest','evidence_at','superseded_at','superseded_by_version_id','created_at','created_by'),
			'canonical_lesson_schedule_events' => array('uid','lesson_id','event_sequence','event_type','from_schedule_version_id','to_schedule_version_id','reason_code','evidence_channel','evidence_reference_digest','recorded_at','recorded_by','created_at','created_by'),
			'canonical_lesson_schedule_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','lesson_id','enrolment_id','term_id','teacher_id','expected_assignment_id','caller_expected_assignment_id','expected_schedule_version_id','expected_lesson_state','duration_override','starts_at_utc','ends_at_utc','occupied_ends_at_utc','duration_minutes','buffer_minutes','duration_source','schedule_timezone','local_wall_date','local_wall_time','availability_override','availability_basis','reason_code','evidence_channel','evidence_reference_digest','evidence_at','override_reason_code','override_evidence_channel','override_evidence_reference_digest','override_evidence_at','result_schedule_version_id','result_event_id','result_state','created_at','created_by'),
		);
		foreach($tables as $table=>$columns){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: canonical schedule table '.$table);
			foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: canonical schedule field '.$table.'.'.$column);
			if($wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: canonical schedule evidence is mutable '.$table);
		}
		foreach(array(array('teacher_schedule_roots','teacher',true,array('teacher_id')),array('canonical_lesson_schedule_versions','lesson_version',true,array('lesson_id','version_number')),array('canonical_lesson_schedule_versions','lesson_applicable',true,array('lesson_id','applicable_slot')),array('canonical_lesson_schedule_versions','teacher_occupancy',false,array('teacher_id','starts_at_utc','occupied_ends_at_utc')),array('canonical_lesson_schedule_events','lesson_sequence',true,array('lesson_id','event_sequence')),array('canonical_lesson_schedule_commands','command_key_digest',true,array('command_key_digest')))as$spec)if(!self::has_index_columns($p.$spec[0],$spec[1],$spec[2],$spec[3]))throw new \RuntimeException('Migration verification failed: canonical schedule index '.$spec[1]);
		foreach(array(array('canonical_lesson_schedule_versions','evidence_reference_digest','char(64)','NO'),array('canonical_lesson_schedule_events','evidence_reference_digest','char(64)','NO'),array('canonical_lesson_schedule_commands','command_key_digest','char(64)','NO'),array('canonical_lesson_schedule_commands','command_payload_digest','char(64)','NO'))as$shape){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");if(!$row||strtolower($row->Type)!==$shape[2]||$row->Null!==$shape[3])throw new \RuntimeException('Migration verification failed: canonical schedule digest structure '.$shape[0].'.'.$shape[1]);}
	}

	/**
	 * Phase 2A.2-R2 renewal, next-Term, recurring collection, recovery, lapse and refund authority.
	 *
	 * Additive only: it creates the recurring-enrolment orchestration storage, performs no backfill,
	 * infers no renewal, settles no obligation, creates no Term/Lesson/schedule row, releases no
	 * protected capacity, delivers no notification and adds no provider column. Money is integer
	 * minor units with an explicit currency; command and event evidence are digest-only and append-only.
	 */
	private static function install_renewal_recurring_enrolment_authority():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}recurring_enrolments (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,enrolment_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,currency char(3) NOT NULL,region_code varchar(8) NOT NULL,collection_mode varchar(16) NOT NULL,state varchar(16) NOT NULL,rule_version varchar(48) NOT NULL,recurring_enrolment_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY enrolment_id(enrolment_id),KEY student_id(student_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recurring_enrolment_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,recurring_enrolment_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,from_collection_mode varchar(16) NULL,to_collection_mode varchar(16) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY enrolment_sequence(recurring_enrolment_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recurring_enrolment_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,recurring_enrolment_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}renewal_cycles (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,recurring_enrolment_id bigint unsigned NOT NULL,sequence int unsigned NOT NULL,source_term_id bigint unsigned NOT NULL,next_term_id bigint unsigned NULL,collection_mode varchar(16) NOT NULL,currency char(3) NOT NULL,amount_minor bigint unsigned NOT NULL,boundary_derived_at datetime NOT NULL,automatic_charge_at datetime NULL,guarantee_deadline_at datetime NULL,state varchar(24) NOT NULL,renewal_cycle_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY cycle_sequence(recurring_enrolment_id,sequence),KEY recurring_enrolment_id(recurring_enrolment_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}renewal_cycle_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,renewal_cycle_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(24) NULL,to_state varchar(24) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY cycle_sequence(renewal_cycle_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}renewal_cycle_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,renewal_cycle_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}collection_intents (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,renewal_cycle_id bigint unsigned NOT NULL,obligation_id bigint unsigned NOT NULL,kind varchar(24) NOT NULL,state varchar(16) NOT NULL,charge_at datetime NULL,failure_reason_code varchar(64) NULL,collection_intent_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY cycle_obligation(renewal_cycle_id,obligation_id),KEY renewal_cycle_id(renewal_cycle_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}collection_intent_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,collection_intent_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY intent_sequence(collection_intent_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}collection_intent_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,collection_intent_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recovery_cases (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,recurring_enrolment_id bigint unsigned NOT NULL,renewal_cycle_id bigint unsigned NOT NULL,collection_intent_id bigint unsigned NOT NULL,state varchar(16) NOT NULL,recovery_case_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY intent_case(collection_intent_id),KEY renewal_cycle_id(renewal_cycle_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recovery_case_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,recovery_case_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY case_sequence(recovery_case_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recovery_case_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,recovery_case_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}refund_review_cases (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,purchase_id bigint unsigned NOT NULL,obligation_id bigint unsigned NOT NULL,evidence_id bigint unsigned NOT NULL,kind varchar(16) NOT NULL,amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,state varchar(24) NOT NULL,academic_consequence varchar(32) NULL,resolution_note text NULL,refund_review_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY evidence_case(evidence_id),KEY purchase_id(purchase_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}refund_review_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,refund_review_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(24) NULL,to_state varchar(24) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY review_sequence(refund_review_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}refund_review_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,refund_review_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recurring_protections (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,renewal_cycle_id bigint unsigned NOT NULL,claim_id bigint unsigned NOT NULL,state varchar(16) NOT NULL,recurring_protection_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY cycle_protection(renewal_cycle_id),UNIQUE KEY claim_protection(claim_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recurring_protection_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,recurring_protection_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY protection_sequence(recurring_protection_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recurring_protection_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,recurring_protection_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed: ' . $wpdb->last_error); }
	}

	/** Fail closed unless the Phase-R2 renewal storage is exactly as designed. */
	private static function verify_renewal_recurring_enrolment_schema(bool $allowLegacyAutomaticChargeColumn=false):void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$spec = array(
			'recurring_enrolments' => array('uid','reference_code','enrolment_id','student_id','course_id','currency','region_code','collection_mode','state','rule_version','recurring_enrolment_version'),
			'recurring_enrolment_events' => array('uid','recurring_enrolment_id','event_sequence','event_type','from_state','to_state','from_collection_mode','to_collection_mode','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by'),
			'recurring_enrolment_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','recurring_enrolment_id','result_state','result_id'),
			'renewal_cycles' => array('uid','reference_code','recurring_enrolment_id','sequence','source_term_id','next_term_id','collection_mode','currency','amount_minor','boundary_derived_at','automatic_charge_at','guarantee_deadline_at','state','renewal_cycle_version'),
			'renewal_cycle_events' => array('uid','renewal_cycle_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by'),
			'renewal_cycle_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','renewal_cycle_id','result_state','result_id'),
			'collection_intents' => array('uid','reference_code','renewal_cycle_id','obligation_id','kind','state','charge_at','failure_reason_code','collection_intent_version'),
			'collection_intent_events' => array('uid','collection_intent_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by'),
			'collection_intent_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','collection_intent_id','result_state','result_id'),
			'recovery_cases' => array('uid','reference_code','recurring_enrolment_id','renewal_cycle_id','collection_intent_id','state','recovery_case_version'),
			'recovery_case_events' => array('uid','recovery_case_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by'),
			'recovery_case_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','recovery_case_id','result_state','result_id'),
			'refund_review_cases' => array('uid','reference_code','purchase_id','obligation_id','evidence_id','kind','amount_minor','currency','state','academic_consequence','resolution_note','refund_review_version'),
			'refund_review_events' => array('uid','refund_review_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by'),
			'refund_review_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','refund_review_id','result_state','result_id'),
			'recurring_protections' => array('uid','reference_code','renewal_cycle_id','claim_id','state','recurring_protection_version'),
			'recurring_protection_events' => array('uid','recurring_protection_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by'),
			'recurring_protection_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','recurring_protection_id','result_state','result_id'),
		);
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) );
			if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: renewal storage must use InnoDB: '.$table);
			foreach ( $columns as $column ) {
				$found = $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" );
				if ( ! $found && $allowLegacyAutomaticChargeColumn && $table === 'renewal_cycles' && $column === 'automatic_charge_at' ) continue;
				if ( ! $found ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			}
			foreach ( array( 'stripe','google','paypal','braintree','provider_subscription','provider_intent' ) as $forbidden ) if ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '%{$forbidden}%'" ) ) throw new \RuntimeException('Migration verification failed: renewal storage must stay provider-neutral: '.$table);
		}
		// The phase owns exactly the storage above: no Lesson, Term, schedule or notification table may
		// be smuggled in beside it, and no extra table may claim an R2-owned prefix.
		$owned = array();
		foreach ( array_keys( $spec ) as $declared ) $owned[ $p . $declared ] = true;
		$ownedPrefixes = array( $p . 'recurring_', $p . 'renewal_', $p . 'collection_intent', $p . 'recovery_', $p . 'refund_review' );
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $p . '%' ) ) as $existing ) {
			$existing = (string) $existing;
			if ( isset( $owned[ $existing ] ) ) continue;
			foreach ( $ownedPrefixes as $prefix ) if ( str_starts_with( $existing, $prefix ) ) throw new \RuntimeException('Migration verification failed: unexpected renewal storage '.$existing);
		}
		foreach ( array('recurring_enrolment_events','recurring_enrolment_commands','renewal_cycle_events','renewal_cycle_commands','collection_intent_events','collection_intent_commands','recovery_case_events','recovery_case_commands','refund_review_events','refund_review_commands','recurring_protection_events','recurring_protection_commands') as $table ) if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE 'updated_at'") ) throw new \RuntimeException('Migration verification failed: renewal evidence must be append-only: '.$table);
		// Append-only renewal storage is digest-only: a raw key or raw reference column beside the
		// keyed digests would persist the credential-like value the digest exists to hide, so the
		// phase never accepts one even though the application layer only ever writes digests.
		foreach ( array('recurring_enrolment_events','recurring_enrolment_commands','renewal_cycle_events','renewal_cycle_commands','collection_intent_events','collection_intent_commands','recovery_case_events','recovery_case_commands','refund_review_events','refund_review_commands','recurring_protection_events','recurring_protection_commands') as $table ) {
			foreach ( array('raw_key','key_value','command_key','idempotency_key','evidence_reference','reference_code','provider_key','secret','token') as $raw ) if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '{$raw}'") ) throw new \RuntimeException('Migration verification failed: renewal evidence must stay digest-only: '.$table.'.'.$raw);
		}
		foreach ( array(
			array('recurring_enrolment_events','evidence_reference_digest'),array('recurring_enrolment_commands','command_key_digest'),array('recurring_enrolment_commands','command_payload_digest'),
			array('renewal_cycle_events','evidence_reference_digest'),array('renewal_cycle_commands','command_key_digest'),array('renewal_cycle_commands','command_payload_digest'),
			array('collection_intent_events','evidence_reference_digest'),array('collection_intent_commands','command_key_digest'),array('collection_intent_commands','command_payload_digest'),
			array('recovery_case_events','evidence_reference_digest'),array('recovery_case_commands','command_key_digest'),array('recovery_case_commands','command_payload_digest'),
			array('refund_review_events','evidence_reference_digest'),array('refund_review_commands','command_key_digest'),array('refund_review_commands','command_payload_digest'),
			array('recurring_protection_events','evidence_reference_digest'),array('recurring_protection_commands','command_key_digest'),array('recurring_protection_commands','command_payload_digest'),
		) as $shape ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");
			if ( ! $row || strtolower( $row->Type ) !== 'char(64)' || $row->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: renewal digest structure '.$shape[0].'.'.$shape[1]);
		}
		foreach ( array(
			array('recurring_enrolments','enrolment_id',true),array('recurring_enrolment_events','enrolment_sequence',true),array('recurring_enrolment_commands','command_key_digest',true),
			array('renewal_cycles','cycle_sequence',true),array('renewal_cycle_events','cycle_sequence',true),array('renewal_cycle_commands','command_key_digest',true),
			array('collection_intents','cycle_obligation',true),array('collection_intent_events','intent_sequence',true),array('collection_intent_commands','command_key_digest',true),
			array('recovery_cases','intent_case',true),array('recovery_case_events','case_sequence',true),array('recovery_case_commands','command_key_digest',true),
			array('refund_review_cases','evidence_case',true),array('refund_review_events','review_sequence',true),array('refund_review_commands','command_key_digest',true),
			array('recurring_protections','cycle_protection',true),array('recurring_protections','claim_protection',true),array('recurring_protection_events','protection_sequence',true),array('recurring_protection_commands','command_key_digest',true),
		) as $index ) if ( ! self::has_index( $p.$index[0], $index[1], $index[2] ) ) throw new \RuntimeException('Migration verification failed: renewal index '.$index[1]);
		$academic = $wpdb->get_row("SHOW COLUMNS FROM {$p}refund_review_cases LIKE 'academic_consequence'");
		if ( ! $academic || $academic->Null !== 'YES' ) throw new \RuntimeException('Migration verification failed: refund academic consequence must stay nullable/unresolved');
		// §6.2.4: the tier-F announced instant is a durable, immutable subject fact, so both columns are
		// nullable-without-default at write time and are never dropped, renamed or retyped afterwards.
		foreach ( array('automatic_charge_at','guarantee_deadline_at') as $instant ) {
			$column = $wpdb->get_row("SHOW COLUMNS FROM {$p}renewal_cycles LIKE '{$instant}'");
			if ( ! $column && $allowLegacyAutomaticChargeColumn && $instant === 'automatic_charge_at' ) continue;
			if ( ! $column || strtolower( $column->Type ) !== 'datetime' || $column->Null !== 'YES' || $column->Default !== null || (string) $column->Extra !== '' ) throw new \RuntimeException('Migration verification failed: durable tier-F instant column '.$instant);
		}
	}

	/**
	 * Phase 2A.2-S canonical notification & communications authority (Schema 032).
	 *
	 * Additive only: it extends the existing `platform_outbox` seam and creates the S-owned
	 * notification storage. No backfill, no inferred notification, no external call, no provider-specific
	 * or raw-payload column, no foreign key or CHECK constraint, and no `INSERT`/`UPDATE` statement.
	 */
	private static function install_notification_communications_authority():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}notification_workflows (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,workflow_key varchar(64) NOT NULL,purpose varchar(48) NULL,state varchar(16) NOT NULL,active_version_id bigint unsigned NULL,workflow_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY workflow_key(workflow_key),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_workflow_versions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,workflow_id bigint unsigned NOT NULL,version_number int unsigned NOT NULL,intent_key varchar(64) NOT NULL,audience varchar(16) NOT NULL,recipient_kind varchar(16) NOT NULL,template_id bigint unsigned NOT NULL,locale varchar(16) NOT NULL,definition_fingerprint char(64) NOT NULL,rule_set_digest char(64) NULL,rule_frozen_at datetime NULL,state varchar(16) NOT NULL,active_slot tinyint unsigned NULL,intent_active_slot tinyint unsigned NULL,supersedes_version_id bigint unsigned NULL,effective_from datetime NOT NULL,retired_at datetime NULL,retired_by bigint unsigned NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY workflow_version(workflow_id,version_number),UNIQUE KEY workflow_active(workflow_id,active_slot),UNIQUE KEY intent_active(intent_key,intent_active_slot),KEY intent_state(intent_key,state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_workflow_rules (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,workflow_version_id bigint unsigned NOT NULL,rule_kind varchar(16) NOT NULL,rule_code varchar(48) NOT NULL,ordinal tinyint unsigned NOT NULL,parameter_a varchar(64) NULL,parameter_b varchar(64) NULL,parameter_c int NULL,parameter_d int NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY version_rule(workflow_version_id,rule_kind,rule_code,ordinal),KEY version_kind(workflow_version_id,rule_kind)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_workflow_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,workflow_id bigint unsigned NULL,workflow_version_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY workflow_id(workflow_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_templates (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,template_key varchar(64) NOT NULL,purpose varchar(48) NULL,locale varchar(16) NULL,state varchar(16) NOT NULL,current_version int unsigned NOT NULL,template_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY template_key(template_key),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_template_versions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,template_id bigint unsigned NOT NULL,version_number int unsigned NOT NULL,locale varchar(16) NULL,subject_template_digest char(64) NOT NULL,body_template_digest char(64) NOT NULL,variable_contract_digest char(64) NOT NULL,variable_contract varchar(191) NULL,required_variable_count tinyint unsigned NOT NULL,definition_fingerprint char(64) NOT NULL,state varchar(16) NOT NULL,effective_from datetime NOT NULL,supersedes_version_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY template_version(template_id,version_number),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_template_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,template_id bigint unsigned NULL,template_version_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY template_id(template_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_rendered_snapshots (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,notification_id bigint unsigned NOT NULL,sequence int unsigned NOT NULL,template_version_id bigint unsigned NOT NULL,supersedes_snapshot_id bigint unsigned NULL,params_digest char(64) NOT NULL,variable_codes varchar(191) NOT NULL,variable_count tinyint unsigned NOT NULL,rendered_params_envelope mediumblob NULL,cipher_version varchar(16) NULL,locale varchar(16) NULL,timezone_basis varchar(24) NULL,rendered_at datetime NOT NULL,rendered_by bigint unsigned NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY notification_sequence(notification_id,sequence),KEY template_version_id(template_version_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notifications (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,notification_key_digest char(64) NOT NULL,workflow_id bigint unsigned NOT NULL,workflow_version_id bigint unsigned NOT NULL,intent_key varchar(64) NOT NULL,audience varchar(16) NOT NULL,recipient_kind varchar(16) NOT NULL,recipient_digest char(64) NOT NULL,recipient_contact_digest char(64) NOT NULL,recipient_contact_envelope mediumblob NULL,contact_cipher_version varchar(16) NULL,contact_expires_at datetime NULL,locale varchar(16) NULL,timezone varchar(64) NOT NULL DEFAULT '',observed_at datetime NULL,schedule_anchor_at datetime NULL,subject_aggregate varchar(32) NOT NULL,subject_aggregate_id bigint unsigned NOT NULL,subject_reference_digest char(64) NOT NULL,template_version_id bigint unsigned NULL,rendered_snapshot_id bigint unsigned NULL,notification_key_scope_digest char(64) NOT NULL,outbox_id bigint unsigned NULL,state varchar(24) NOT NULL,scheduled_for datetime NULL,expires_at datetime NULL,priority tinyint unsigned NULL,deferral_count smallint unsigned NOT NULL DEFAULT 0,suppression_id bigint unsigned NULL,failure_reason_code varchar(64) NULL,delivered_at datetime NULL,notification_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY notification_key_digest(notification_key_digest),UNIQUE KEY outbox_id(outbox_id),KEY state_scheduled(state,scheduled_for),KEY subject(subject_aggregate,subject_aggregate_id),KEY recipient(recipient_digest),KEY version_intent(workflow_version_id,intent_key)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,notification_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(24) NULL,to_state varchar(24) NOT NULL,reason_code varchar(64) NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY notification_sequence(notification_id,event_sequence),KEY event_type(event_type)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,notification_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY notification_id(notification_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_attempts (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,notification_id bigint unsigned NOT NULL,outbox_id bigint unsigned NOT NULL,attempt_sequence int unsigned NOT NULL,lease_token_digest char(64) NOT NULL,state varchar(16) NOT NULL,leased_at datetime NOT NULL,lease_expires_at datetime NOT NULL,finished_at datetime NULL,outcome_code varchar(64) NULL,failure_class varchar(24) NULL,duration_ms int unsigned NULL,applied_jitter_bp smallint unsigned NULL,base_backoff_seconds int unsigned NULL,backoff_seconds int unsigned NULL,next_available_at datetime NULL,attempt_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY attempt_lease(notification_id,attempt_sequence),UNIQUE KEY lease_token_digest(lease_token_digest),KEY state_expires(state,lease_expires_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_attempt_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,attempt_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,reason_code varchar(64) NULL,evidence_reference_digest char(64) NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY attempt_sequence(attempt_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_deliveries (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,notification_id bigint unsigned NOT NULL,attempt_id bigint unsigned NOT NULL,delivery_sequence int unsigned NOT NULL,delivery_state varchar(16) NOT NULL,delivery_rank tinyint unsigned NOT NULL,provider_fact_digest char(64) NOT NULL,provider_event_reference_digest char(64) NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,applied tinyint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY notification_delivery(notification_id,delivery_sequence),UNIQUE KEY provider_reference(provider_event_reference_digest),KEY delivery_state(delivery_state,applied)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_suppressions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,subject_kind varchar(16) NOT NULL,subject_digest char(64) NOT NULL,purpose varchar(48) NOT NULL,reason_code varchar(64) NOT NULL,state varchar(16) NOT NULL,effective_from datetime NOT NULL,expires_at datetime NULL,released_at datetime NULL,released_by bigint unsigned NULL,suppression_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY subject_state(subject_digest,state),KEY purpose_state(purpose,state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_suppression_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,suppression_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(32) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,reason_code varchar(64) NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY suppression_sequence(suppression_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_suppression_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,suppression_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY suppression_id(suppression_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_privacy_tombstones (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,notification_id bigint unsigned NOT NULL,subject_reference_digest char(64) NOT NULL,erased_scope varchar(24) NOT NULL,erased_at datetime NOT NULL,erased_by bigint unsigned NOT NULL,reason_code varchar(64) NOT NULL,integrity_digest char(64) NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY notification_id(notification_id)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed: ' . $wpdb->last_error); }
		self::install_notification_outbox_extension();
	}

	/** Schema 033: bounded Core-dataset operational evidence only. No backfill or domain-row creation. */
	private static function install_core_dataset_technical_prerequisites():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
		"CREATE TABLE {$p}core_dataset_provenance (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,entity_kind varchar(32) NOT NULL,entity_id bigint unsigned NOT NULL,actor_id bigint unsigned NULL,provenance_kind varchar(32) NOT NULL,source_reference_digest char(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY entity_source(entity_kind,entity_id,provenance_kind,source_reference_digest),KEY entity(entity_kind,entity_id),KEY actor(actor_id)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}core_dataset_reconciliation_runs (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,scope_kind varchar(32) NOT NULL,expected_digest char(64) NOT NULL,actual_digest char(64) NOT NULL,expected_count int unsigned NOT NULL,actual_count int unsigned NOT NULL,match_state varchar(16) NOT NULL,started_at datetime NOT NULL,completed_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY scope_state(scope_kind,match_state),KEY actual_digest(actual_digest)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}core_dataset_reconciliation_findings (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,run_id bigint unsigned NOT NULL,finding_sequence int unsigned NOT NULL,entity_kind varchar(32) NOT NULL,entity_id bigint unsigned NULL,finding_code varchar(64) NOT NULL,expected_digest char(64) NULL,actual_digest char(64) NULL,detail_digest char(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY run_sequence(run_id,finding_sequence),KEY run_code(run_id,finding_code),KEY entity(entity_kind,entity_id)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}core_dataset_operator_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,target_kind varchar(32) NOT NULL,target_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_id bigint unsigned NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,reason_code varchar(64) NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY target(target_kind,target_id),KEY operation(operation)) ENGINE=InnoDB $c",
		"CREATE TABLE {$p}core_dataset_corrections (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,entity_kind varchar(32) NOT NULL,entity_id bigint unsigned NOT NULL,correction_sequence int unsigned NOT NULL,prior_digest char(64) NOT NULL,corrected_digest char(64) NOT NULL,reason_code varchar(64) NOT NULL,note_digest char(64) NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY entity_sequence(entity_kind,entity_id,correction_sequence),KEY entity(entity_kind,entity_id),KEY prior_digest(prior_digest)) ENGINE=InnoDB $c"
		); foreach($tables as$sql){dbDelta($sql);if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: '.$wpdb->last_error);}
	}
	private static function verify_core_dataset_technical_prerequisites_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $spec=array('core_dataset_provenance'=>array('uid','entity_kind','entity_id','actor_id','provenance_kind','source_reference_digest','evidence_channel','evidence_at','recorded_at','recorded_by'),'core_dataset_reconciliation_runs'=>array('uid','scope_kind','expected_digest','actual_digest','expected_count','actual_count','match_state','started_at','completed_at','recorded_by'),'core_dataset_reconciliation_findings'=>array('uid','run_id','finding_sequence','entity_kind','entity_id','finding_code','expected_digest','actual_digest','detail_digest'),'core_dataset_operator_commands'=>array('uid','operation','command_key_digest','command_payload_digest','target_kind','target_id','result_state','result_id','evidence_channel','evidence_reference_digest','reason_code','recorded_at','recorded_by'),'core_dataset_corrections'=>array('uid','entity_kind','entity_id','correction_sequence','prior_digest','corrected_digest','reason_code','note_digest','evidence_channel','evidence_reference_digest','evidence_at','recorded_at','recorded_by'));
		foreach($spec as$name=>$columns){$table=$p.$name;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing Core readiness table '.$name);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: Core readiness engine '.$name);foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: Core readiness column '.$name.'.'.$column);if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: Core readiness append-only table '.$name);}
		foreach(array('core_dataset_provenance','core_dataset_reconciliation_runs','core_dataset_reconciliation_findings','core_dataset_operator_commands','core_dataset_corrections') as$name)foreach(array('source_reference_digest','expected_digest','actual_digest','detail_digest','command_key_digest','command_payload_digest','evidence_reference_digest','prior_digest','corrected_digest') as$column){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$name} LIKE '{$column}'");if($row&&strtolower((string)$row->Type)!=='char(64)')throw new \RuntimeException('Migration verification failed: Core readiness digest '.$name.'.'.$column);}
	}

	/**
	 * Extend the *existing* `platform_outbox` seam additively (§7.1).
	 *
	 * Every added column is nullable with no default, so existing rows keep NULL and no implicit row
	 * rewrite occurs, and the added unique `notification_id` key constrains only that new NULL column.
	 * This is deliberately introspection-driven rather than dependent on `dbDelta`, exactly like the
	 * earlier additive-column corrections in this migrator: only genuinely absent columns/indexes are
	 * altered, and no pre-existing column, index or default is touched.
	 */
	private static function install_notification_outbox_extension():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_'; $outbox = $p . 'platform_outbox';
		$columns = array(
			'notification_id' => 'bigint unsigned NULL',
			'workflow_key' => 'varchar(64) NULL',
			'workflow_version' => 'int unsigned NULL',
			'intent_key' => 'varchar(64) NULL',
			'audience' => 'varchar(16) NULL',
			'scheduled_for' => 'datetime NULL',
			'expires_at' => 'datetime NULL',
			'deferral_count' => 'smallint unsigned NULL',
			'priority' => 'tinyint unsigned NULL',
			'lease_token_digest' => 'char(64) NULL',
			'failure_reason_code' => 'varchar(64) NULL',
		);
		foreach ( $columns as $name => $definition ) {
			if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$outbox} LIKE '{$name}'" ) && $wpdb->query( "ALTER TABLE {$outbox} ADD COLUMN {$name} {$definition}" ) === false ) throw new \RuntimeException('Migration operation failed: platform_outbox.'.$name);
		}
		$indexes = array(
			array('notification_id','notification_id',true),
			array('dispatch','status,scheduled_for,available_at',false),
			array('intent_version','intent_key,workflow_version',false),
		);
		foreach ( $indexes as $index ) {
			if ( self::has_index( $outbox, $index[0], $index[2] ) ) continue;
			$sql = 'ALTER TABLE '.$outbox.' ADD '.($index[2] ? 'UNIQUE ' : '').'KEY '.$index[0].'('.$index[1].')';
			if ( $wpdb->query( $sql ) === false ) throw new \RuntimeException('Migration operation failed: platform_outbox index '.$index[0]);
		}
	}

	/**
	 * §7.3 — fail closed unless Schema 032 is exactly as designed.
	 *
	 * It rejects a missing or renamed pre-existing `platform_outbox` column/index, a missing, non-unique
	 * or renamed `notification_id` key, a provider-specific or raw-payload column, an `updated_at`/raw-key
	 * column on any append-only or immutable S table, a malformed `char(64)` digest, a non-InnoDB table,
	 * a foreign key or CHECK constraint, and any unexpected or smuggled storage.
	 */
	private static function verify_notification_communications_schema():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$spec = array(
			'notification_workflows' => array('uid','reference_code','workflow_key','purpose','state','active_version_id','workflow_version'),
			'notification_workflow_versions' => array('uid','workflow_id','version_number','intent_key','audience','recipient_kind','template_id','locale','definition_fingerprint','rule_set_digest','rule_frozen_at','state','active_slot','intent_active_slot','supersedes_version_id','effective_from','retired_at','retired_by'),
			'notification_workflow_rules' => array('uid','workflow_version_id','rule_kind','rule_code','ordinal','parameter_a','parameter_b','parameter_c','parameter_d','recorded_at','recorded_by'),
			'notification_workflow_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','workflow_id','workflow_version_id','result_state','result_id'),
			'notification_templates' => array('uid','reference_code','template_key','purpose','locale','state','current_version','template_version'),
			'notification_template_versions' => array('uid','template_id','version_number','locale','subject_template_digest','body_template_digest','variable_contract_digest','variable_contract','required_variable_count','definition_fingerprint','state','effective_from','supersedes_version_id'),
			'notification_template_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','template_id','template_version_id','result_state','result_id'),
			'notification_rendered_snapshots' => array('uid','notification_id','sequence','template_version_id','supersedes_snapshot_id','params_digest','variable_codes','variable_count','rendered_params_envelope','cipher_version','locale','timezone_basis','rendered_at','rendered_by'),
			'notifications' => array('uid','reference_code','notification_key_digest','workflow_id','workflow_version_id','intent_key','audience','recipient_kind','recipient_digest','recipient_contact_digest','recipient_contact_envelope','contact_cipher_version','contact_expires_at','locale','timezone','observed_at','schedule_anchor_at','subject_aggregate','subject_aggregate_id','subject_reference_digest','template_version_id','rendered_snapshot_id','notification_key_scope_digest','outbox_id','state','scheduled_for','expires_at','priority','deferral_count','suppression_id','failure_reason_code','delivered_at','notification_version'),
			'notification_events' => array('uid','notification_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by'),
			'notification_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','notification_id','result_state','result_id'),
			'notification_attempts' => array('uid','notification_id','outbox_id','attempt_sequence','lease_token_digest','state','leased_at','lease_expires_at','finished_at','outcome_code','failure_class','duration_ms','applied_jitter_bp','base_backoff_seconds','backoff_seconds','next_available_at','attempt_version'),
			'notification_attempt_events' => array('uid','attempt_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_reference_digest','occurred_at','recorded_at','recorded_by'),
			'notification_deliveries' => array('uid','notification_id','attempt_id','delivery_sequence','delivery_state','delivery_rank','provider_fact_digest','provider_event_reference_digest','occurred_at','recorded_at','applied'),
			'notification_suppressions' => array('uid','reference_code','subject_kind','subject_digest','purpose','reason_code','state','effective_from','expires_at','released_at','released_by','suppression_version'),
			'notification_suppression_events' => array('uid','suppression_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by'),
			'notification_suppression_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','suppression_id','result_state','result_id'),
			'notification_privacy_tombstones' => array('uid','notification_id','subject_reference_digest','erased_scope','erased_at','erased_by','reason_code','integrity_digest'),
		);
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			if ( strcasecmp( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) ), 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: notification table must use InnoDB: '.$table);
			foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			foreach ( array('stripe','google','paypal','webhook','provider_template','provider_message','raw_payload','payload_body','channel_default') as $forbidden ) if ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '%{$forbidden}%'" ) ) throw new \RuntimeException('Migration verification failed: notification storage must stay provider-neutral: '.$table);
			$foreign = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND CONSTRAINT_TYPE IN ('FOREIGN KEY','CHECK')", $physical ) );
			if ( $foreign > 0 ) throw new \RuntimeException('Migration verification failed: notification storage must not use foreign keys or CHECK constraints: '.$table);
		}
		// Immutable and append-only storage never gains an `updated_at`, and digest-only storage never gains a
		// raw key or raw reference column.
		foreach ( array('notification_workflow_rules','notification_workflow_commands','notification_template_versions','notification_template_commands','notification_rendered_snapshots','notification_events','notification_commands','notification_attempt_events','notification_deliveries','notification_suppression_events','notification_suppression_commands','notification_privacy_tombstones') as $table ) {
			if ( $wpdb->get_row( "SHOW COLUMNS FROM {$p}{$table} LIKE 'updated_at'" ) ) throw new \RuntimeException('Migration verification failed: notification evidence must be append-only: '.$table);
		}
		foreach ( array('notification_workflow_commands','notification_template_commands','notification_commands','notification_suppression_commands') as $table ) {
			foreach ( array('raw_key','key_value','command_key','idempotency_key') as $raw ) if ( $wpdb->get_row( "SHOW COLUMNS FROM {$p}{$table} LIKE '{$raw}'" ) ) throw new \RuntimeException('Migration verification failed: notification commands must stay digest-only: '.$table.'.'.$raw);
		}
		// Every declared digest column is exactly `char(64)` and NOT NULL.
		foreach ( array(
			array('notification_workflow_versions','definition_fingerprint'),array('notification_workflow_commands','command_key_digest'),array('notification_workflow_commands','command_payload_digest'),
			array('notification_template_versions','subject_template_digest'),array('notification_template_versions','body_template_digest'),array('notification_template_versions','variable_contract_digest'),array('notification_template_versions','definition_fingerprint'),
			array('notification_rendered_snapshots','params_digest'),array('notifications','notification_key_digest'),array('notifications','recipient_digest'),array('notifications','recipient_contact_digest'),array('notifications','subject_reference_digest'),array('notifications','notification_key_scope_digest'),
			array('notification_attempts','lease_token_digest'),array('notification_deliveries','provider_fact_digest'),array('notification_deliveries','provider_event_reference_digest'),
			array('notification_suppressions','subject_digest'),array('notification_privacy_tombstones','subject_reference_digest'),array('notification_privacy_tombstones','integrity_digest'),
		) as $shape ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");
			if ( ! $row || strtolower( $row->Type ) !== 'char(64)' || $row->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: notification digest structure '.$shape[0].'.'.$shape[1]);
		}
		foreach ( array(
			array('notification_workflows','workflow_key',true),array('notification_workflow_versions','workflow_version',true),array('notification_workflow_versions','workflow_active',true),array('notification_workflow_versions','intent_active',true),
			array('notification_workflow_rules','version_rule',true),array('notification_workflow_commands','command_key_digest',true),
			array('notification_templates','template_key',true),array('notification_template_versions','template_version',true),array('notification_template_commands','command_key_digest',true),
			array('notification_rendered_snapshots','notification_sequence',true),array('notifications','notification_key_digest',true),array('notifications','outbox_id',true),
			array('notification_events','notification_sequence',true),array('notification_commands','command_key_digest',true),
			array('notification_attempts','attempt_lease',true),array('notification_attempts','lease_token_digest',true),array('notification_attempt_events','attempt_sequence',true),
			array('notification_deliveries','notification_delivery',true),array('notification_deliveries','provider_reference',true),
			array('notification_suppression_commands','command_key_digest',true),array('notification_privacy_tombstones','notification_id',true),
		) as $index ) if ( ! self::has_index( $p.$index[0], $index[1], $index[2] ) ) throw new \RuntimeException('Migration verification failed: notification index '.$index[1]);
		foreach ( array( array('workflow_active','workflow_id','active_slot'), array('intent_active','intent_key','intent_active_slot') ) as $slot ) if ( ! self::has_index_columns( $p.'notification_workflow_versions', $slot[0], true, array($slot[1],$slot[2]) ) ) throw new \RuntimeException('Migration verification failed: notification routing slot '.$slot[0]);
		// The S-owned tables are exactly the eighteen declared ones; migration 077 additionally owns the
		// two manual-send tables, whitelisted here so 032 never rejects them as unexpected storage.
		// Migration 103 additionally owns the six rule-engine tables on the same terms.
		$owned = array(); foreach ( array_keys( $spec ) as $declared ) $owned[ $p . $declared ] = true;
		$owned[ $p . 'notification_manual_send_batches' ] = true;
		$owned[ $p . 'notification_manual_send_recipients' ] = true;
		$owned[ $p . 'notification_rule_definitions' ] = true;
		$owned[ $p . 'notification_rule_versions' ] = true;
		$owned[ $p . 'notification_rule_events' ] = true;
		$owned[ $p . 'notification_rule_deliveries' ] = true;
		$owned[ $p . 'notification_rule_attempts' ] = true;
		$owned[ $p . 'notification_rule_logs' ] = true;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $p . 'notification%' ) ) as $existing ) {
			$existing = (string) $existing;
			if ( ! isset( $owned[ $existing ] ) ) throw new \RuntimeException('Migration verification failed: unexpected notification storage '.$existing);
		}
		if ( count( $spec ) !== 18 ) throw new \RuntimeException('Migration verification failed: notification storage table count');
		self::verify_notification_outbox_extension();
		self::verify_notification_authority_data();
	}

	/** §7.1/§12 — the `platform_outbox` extension preserves the shared seam exactly. */
	private static function verify_notification_outbox_extension():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_'; $outbox = $p . 'platform_outbox';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $outbox ) ) !== $outbox ) throw new \RuntimeException('Migration verification failed: missing platform_outbox');
		$status = $wpdb->get_row("SHOW COLUMNS FROM {$outbox} LIKE 'status'");
		if ( ! $status || strtolower( $status->Type ) !== 'varchar(16)' || $status->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: platform_outbox status contract');
		$attempts = $wpdb->get_row("SHOW COLUMNS FROM {$outbox} LIKE 'attempt_count'");
		if ( ! $attempts || preg_match( '/^smallint(?:\\(\\d+\\))? unsigned$/', strtolower( (string) $attempts->Type ) ) !== 1 ) throw new \RuntimeException('Migration verification failed: platform_outbox attempt counter');
		if ( $wpdb->get_row("SHOW COLUMNS FROM {$outbox} LIKE 'updated_at'") ) throw new \RuntimeException('Migration verification failed: platform_outbox must not gain updated_at');
		foreach ( array('stripe','google','paypal','webhook','provider_template','raw_payload') as $forbidden ) if ( $wpdb->get_row( "SHOW COLUMNS FROM {$outbox} LIKE '%{$forbidden}%'" ) ) throw new \RuntimeException('Migration verification failed: platform_outbox must stay provider-neutral: '.$forbidden);
		foreach ( array('notification_id','workflow_key','workflow_version','intent_key','audience','scheduled_for','expires_at','deferral_count','priority','lease_token_digest','failure_reason_code') as $column ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$outbox} LIKE '{$column}'");
			if ( ! $row || $row->Null !== 'YES' || $row->Default !== null ) throw new \RuntimeException('Migration verification failed: platform_outbox added column '.$column);
		}
		foreach ( array( array('idempotency_key',true), array('notification_id',true) ) as $index ) if ( ! self::has_index( $outbox, $index[0], $index[1] ) ) throw new \RuntimeException('Migration verification failed: platform_outbox unique key '.$index[0]);
		if ( ! self::has_index_columns( $outbox, 'available', false, array('status','available_at') ) ) throw new \RuntimeException('Migration verification failed: platform_outbox claim index');
		if ( ! self::has_index_columns( $outbox, 'invitation_generation', false, array('invitation_id','generation_id') ) ) throw new \RuntimeException('Migration verification failed: platform_outbox invitation index');
		if ( ! self::has_index_columns( $outbox, 'dispatch', false, array('status','scheduled_for','available_at') ) ) throw new \RuntimeException('Migration verification failed: platform_outbox dispatch index');
		if ( ! self::has_index_columns( $outbox, 'intent_version', false, array('intent_key','workflow_version') ) ) throw new \RuntimeException('Migration verification failed: platform_outbox intent index');
	}

	/**
	 * §7.3 — the row-level half of the S verifier: routing/freeze state, the frozen rule digest, the
	 * mirrored outbox schedule and the closed exhaustion partition.
	 *
	 * The checks are read-only and fail closed by code; they never repair a row.
	 */
	private static function verify_notification_authority_data():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$versions = $wpdb->get_results( "SELECT * FROM {$p}notification_workflow_versions WHERE state = 'active'" ) ?: array();
		$routed = array();
		foreach ( $versions as $version ) {
			$intent = (string) $version->intent_key;
			if ( isset( $routed[ $intent ] ) ) throw new \RuntimeException('Migration verification failed: two active versions route '.$intent);
			$routed[ $intent ] = true;
			if ( (int) $version->active_slot !== 1 || (int) $version->intent_active_slot !== 1 ) throw new \RuntimeException('Migration verification failed: active version routing slot');
			if ( $version->rule_set_digest === null || $version->rule_frozen_at === null ) throw new \RuntimeException('Migration verification failed: active version must be frozen');
			try {
				$rules = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}notification_workflow_rules WHERE workflow_version_id = %d ORDER BY rule_kind,rule_code,ordinal", (int) $version->id ) ) ?: array();
				$rows = array(); foreach ( $rules as $rule ) $rows[] = array(
					'rule_kind' => (string) $rule->rule_kind, 'rule_code' => (string) $rule->rule_code, 'ordinal' => (int) $rule->ordinal,
					'parameter_a' => $rule->parameter_a, 'parameter_b' => $rule->parameter_b, 'parameter_c' => $rule->parameter_c, 'parameter_d' => $rule->parameter_d,
				);
				\Delnavazan\Platform\Core\Application\NotificationIntegrity::versionIntegrity( $version, $rows );
			} catch ( \Throwable $error ) {
				throw new \RuntimeException('Migration verification failed: active version integrity: '.$error->getMessage());
			}
		}
		// Every S-owned outbox row mirrors its notification's locked derivation, no S-owned row exists without
		// one, and the 1:1 relationship holds on **both** sides: the row must name its notification and the
		// notification's own `outbox_id` must name that same row (§6.5/§7.1).
		$rows = $wpdb->get_results( "SELECT o.id AS outbox_id,o.notification_id,o.scheduled_for,o.expires_at,o.deferral_count,o.available_at,n.id AS notification_id_check,n.outbox_id AS n_outbox,n.state,n.scheduled_for AS n_scheduled,n.expires_at AS n_expires,n.deferral_count AS n_count,(SELECT MAX(next_available_at) FROM {$p}notification_attempts a WHERE a.notification_id=n.id) AS last_rearm FROM {$p}platform_outbox o LEFT JOIN {$p}notifications n ON n.id=o.notification_id WHERE o.notification_id IS NOT NULL" ) ?: array();
		foreach ( $rows as $row ) {
			if ( $row->notification_id_check === null ) throw new \RuntimeException('Migration verification failed: orphan outbox row');
			// The reciprocal pointer is part of the row proof: a NULL aggregate pointer, or one naming a
			// different valid/legacy row, is refused even though this row mirrors its schedule exactly.
			if ( $row->n_outbox === null || (int) $row->n_outbox !== (int) $row->outbox_id ) throw new \RuntimeException('Migration verification failed: notification outbox pointer divergence');
			if ( $row->n_scheduled === null ) {
				if ( $row->scheduled_for !== null || $row->expires_at !== null || $row->deferral_count !== null ) throw new \RuntimeException('Migration verification failed: pre-scheduling mirror');
				continue;
			}
			if ( (string) $row->scheduled_for !== (string) $row->n_scheduled || (string) $row->expires_at !== (string) $row->n_expires || (int) $row->deferral_count !== (int) $row->n_count ) throw new \RuntimeException('Migration verification failed: outbox mirror divergence');
			$allowed = array( (string) $row->n_scheduled );
			if ( $row->last_rearm !== null ) $allowed[] = (string) $row->last_rearm;
			if ( ! in_array( (string) $row->available_at, $allowed, true ) ) throw new \RuntimeException('Migration verification failed: outbox available_at contract');
		}
		// §6.5/§7.1 — the same 1:1 relation stated from the aggregate side as a row-level anti-join: every
		// S-owned notification must own the one outbox row its lease/dispatch state lives on. The loop above
		// only visits rows that still name a notification, so a pair whose **both** pointers were cleared
		// would otherwise pass this verifier with no mirror row at all — the pair is refused here, with the
		// same diagnostic the shared aggregate verification reports below, instead of being read as valid.
		$unmirrored = $wpdb->get_col( "SELECT n.id FROM {$p}notifications n LEFT JOIN {$p}platform_outbox o ON o.notification_id = n.id WHERE o.id IS NULL" ) ?: array();
		if ( $unmirrored !== array() ) throw new \RuntimeException('Migration verification failed: notification without an outbox mirror: schedule_derivation_divergence');
		// §7.3 — the aggregate half of the S verifier: every S-owned notification re-derives its persisted
		// schedule from its frozen rules, resolves its tier-F instant from the persisted subject column, and
		// proves each closed attempt's closure partition and persisted retry schedule. The outbox mirror is
		// checked row-to-row just above *and* handed to the same shared aggregate verification the protected
		// reads and the dispatch claim run, so a mirrored row can never disagree with its aggregate — or go
		// missing behind one, or be a row the aggregate does not point at — and still pass verification.
		$notifications = $wpdb->get_results( "SELECT * FROM {$p}notifications" ) ?: array();
		foreach ( $notifications as $notification ) {
			try {
				$version = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}notification_workflow_versions WHERE id=%d", (int) $notification->workflow_version_id ) );
				if ( ! $version ) throw new \RuntimeException('workflow_version_integrity');
				$tier = \Delnavazan\Platform\Core\Application\NotificationRule::intentTier( (string) $notification->intent_key );
				$binding = \Delnavazan\Platform\Core\Application\NotificationRule::requiredBinding( (string) $notification->intent_key );
				$ruleRows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}notification_workflow_rules WHERE workflow_version_id=%d ORDER BY rule_kind,rule_code,ordinal", (int) $version->id ) ) ?: array();
				$rules = array();
				foreach ( $ruleRows as $rule ) $rules[] = array(
					'rule_kind' => (string) $rule->rule_kind, 'rule_code' => (string) $rule->rule_code, 'ordinal' => (int) $rule->ordinal,
					'parameter_a' => $rule->parameter_a, 'parameter_b' => $rule->parameter_b, 'parameter_c' => $rule->parameter_c, 'parameter_d' => $rule->parameter_d,
				);
				$composition = \Delnavazan\Platform\Core\Application\NotificationSchedule::validateComposition( array_values( array_filter( $rules, static fn(array $rule):bool => $rule['rule_kind'] === 'schedule' ) ), $tier );
				$policy = \Delnavazan\Platform\Core\Application\NotificationRetry::validatePolicy( array_values( array_filter( $rules, static fn(array $rule):bool => $rule['rule_kind'] === 'retry' ) ) );
				$subjectInstant = $tier === 'F' ? \Delnavazan\Platform\Core\Application\NotificationIntegrity::persistedInstant( (string) $binding['aggregate'], (int) $notification->subject_aggregate_id, $binding['instant'] ) : null;
				$attempts = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}notification_attempts WHERE notification_id=%d ORDER BY attempt_sequence", (int) $notification->id ) ) ?: array();
				$mirror = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}platform_outbox WHERE notification_id=%d", (int) $notification->id ) );
				\Delnavazan\Platform\Core\Application\NotificationIntegrity::aggregateIntegrity( $notification, $composition, $policy, $subjectInstant, $mirror, $attempts, (int) $version->version_number );
			} catch ( \Throwable $error ) {
				throw new \RuntimeException('Migration verification failed: notification aggregate: '.$error->getMessage());
			}
		}
	}

	/**
	 * Administrator manual send (migration 077). Additive only: two tables for crash-safe, atomic
	 * batch idempotency and per-recipient delivery state. No provider identifier, join URL or contact
	 * digest beyond the recipient address itself is stored, and no foreign key or CHECK is used.
	 */
	private static function install_notification_manual_send():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}notification_manual_send_batches (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_key_digest char(64) NOT NULL,channel varchar(16) NOT NULL,audience varchar(191) NOT NULL,state varchar(16) NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}notification_manual_send_recipients (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,batch_id bigint unsigned NOT NULL,contact varchar(32) NOT NULL,contact_digest char(64) NOT NULL,audience varchar(16) NOT NULL,subject_id bigint unsigned NULL,state varchar(16) NOT NULL,failure_reason varchar(64) NULL,provider_reference_digest char(64) NOT NULL DEFAULT '',claimed_at datetime NULL,finished_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY batch_contact(batch_id,contact_digest),KEY batch_state(batch_id,state),KEY contact_digest(contact_digest)) ENGINE=InnoDB $c",
		);
		foreach($tables as $sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: '.$wpdb->last_error);}
	}
	private static function verify_notification_manual_send_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array('notification_manual_send_batches'=>array('uid','command_key_digest','channel','audience','state'),'notification_manual_send_recipients'=>array('uid','batch_id','contact','contact_digest','audience','subject_id','state','failure_reason','provider_reference_digest','claimed_at','finished_at')) as $table=>$columns){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: manual send table must use InnoDB: '.$table);
			if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND CONSTRAINT_TYPE IN ('FOREIGN KEY','CHECK')",$physical))!==0)throw new \RuntimeException('Migration verification failed: manual send storage must not use foreign keys: '.$table);
			foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
		}
		foreach(array(array('notification_manual_send_batches','command_key_digest'),array('notification_manual_send_recipients','contact_digest'),array('notification_manual_send_recipients','provider_reference_digest')) as $shape){
			$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");
			if(!$row||strtolower($row->Type)!=='char(64)'||$row->Null!=='NO')throw new \RuntimeException('Migration verification failed: manual send digest structure '.$shape[0].'.'.$shape[1]);
		}
		if(!self::has_index($p.'notification_manual_send_batches','command_key_digest',true)||!self::has_index($p.'notification_manual_send_recipients','batch_contact',true))throw new \RuntimeException('Migration verification failed: manual send unique keys');
	}

	/**
	 * Schema 078: owner-imported People-directory contacts.
	 *
	 * Additive only. One small contact table holds leads the owner imported from a
	 * spreadsheet (name, phone, email, city/country, instrument, teacher name as given,
	 * source, created_at, and a nullable matched Student/Teacher id). The importer is
	 * generic: no real name, phone or email is committed to the repository, and the
	 * data is applied at runtime only. No existing table is altered and no backfill,
	 * enrolment, notification or provider row is written.
	 */
	private static function install_people_directory_contacts():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$sql="CREATE TABLE {$p}academy_directory_contacts (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,name varchar(191) NOT NULL,phone varchar(32) NULL,email varchar(254) NULL,city varchar(191) NULL,country_code char(2) NULL,instrument varchar(191) NULL,teacher_name varchar(191) NULL,source varchar(32) NOT NULL DEFAULT 'csv_import',matched_student_id bigint unsigned NULL,matched_teacher_id bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY phone(phone),KEY email(email),KEY matched_student(matched_student_id),KEY matched_teacher(matched_teacher_id),KEY source(source)) ENGINE=InnoDB $c";
		dbDelta(self::dbdelta_sql($sql));
		if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: academy_directory_contacts');
	}
	private static function verify_people_directory_contacts_schema():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_academy_directory_contacts';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing academy_directory_contacts');
		if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: academy_directory_contacts must use InnoDB');
		if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND CONSTRAINT_TYPE IN ('FOREIGN KEY','CHECK')",$table))!==0)throw new \RuntimeException('Migration verification failed: academy_directory_contacts must not use foreign keys or CHECK constraints');
		foreach(array('uid','name','phone','email','city','country_code','instrument','teacher_name','source','matched_student_id','matched_teacher_id','created_at','created_by') as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing academy_directory_contacts.'.$column);
		if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: academy_directory_contacts must be append-only');
		foreach(array('matched_student','matched_teacher','phone','email','source') as $index)if(!self::has_index($table,$index,false))throw new \RuntimeException('Migration verification failed: academy_directory_contacts index '.$index);
		if(!self::has_index($table,'uid',true))throw new \RuntimeException('Migration verification failed: academy_directory_contacts unique uid');
	}

	/**
	 * Schema 080: effective-dated Teacher booking priority.
	 *
	 * Additive only. One live row per scope; disabling closes the live row and
	 * preserves history. No PII, no Student or booking reference.
	 */
	private static function install_teacher_booking_priorities():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		dbDelta(self::dbdelta_sql("CREATE TABLE {$p}teacher_booking_priorities (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,teacher_id bigint unsigned NOT NULL,scope_kind varchar(16) NOT NULL,course_scope_id bigint unsigned NOT NULL DEFAULT 0,state varchar(16) NOT NULL,active_slot tinyint unsigned NULL,effective_from datetime NOT NULL,effective_until datetime NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY teacher_scope_slot(teacher_id,scope_kind,course_scope_id,active_slot),KEY teacher_state(teacher_id,state),KEY course_scope(course_scope_id),KEY effective(effective_from,effective_until)) ENGINE=InnoDB $c"));
		if($wpdb->last_error!=='')throw new \RuntimeException('Teacher booking priority migration failed: '.$wpdb->last_error);
	}
	private static function verify_teacher_booking_priorities_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $table=$p.'teacher_booking_priorities';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Migration verification failed: missing teacher_booking_priorities');
		if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: teacher_booking_priorities must use InnoDB');
		foreach(array('uid','teacher_id','scope_kind','course_scope_id','state','active_slot','effective_from','effective_until','reason_code','created_at','created_by','updated_at','updated_by') as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing teacher_booking_priorities.'.$column);
		foreach(array('stripe_secret','api_key','card','iban','client_secret','email','phone','student','name','payload') as $forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '%{$forbidden}%'"))throw new \RuntimeException('Migration verification failed: teacher_booking_priorities must not store PII or provider secrets');
		if(!self::has_index($table,'uid',true)||!self::has_index($table,'teacher_scope_slot',true))throw new \RuntimeException('Migration verification failed: teacher_booking_priorities unique scope');
		$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE scope_kind NOT IN ('teacher','teacher_course') OR state NOT IN ('active','inactive') OR (active_slot IS NOT NULL AND active_slot<>1) OR (scope_kind='teacher' AND course_scope_id<>0) OR (scope_kind='teacher_course' AND course_scope_id<1) OR (effective_until IS NOT NULL AND effective_until<effective_from)");
		if($invalid!==0)throw new \RuntimeException('Migration verification failed: invalid teacher booking priority');
	}
	/**
	 * Schema 082: time-set versioning for the re-offer lift.
	 *
	 * Additive column plus a widened unique key on the offer and decline ledgers.
	 * Existing rows are backfilled to the request's current requested-time version,
	 * so no historical offer or decline is reinterpreted as belonging to a new set.
	 */
	private static function install_booking_reoffer_lift():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array($p.'booking_allocation_offers',$p.'booking_request_teacher_declines') as $table){
			$added=false;
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'time_set_version'")){
				if($wpdb->query("ALTER TABLE {$table} ADD COLUMN time_set_version int unsigned NOT NULL DEFAULT 1 AFTER teacher_id")===false)throw new \RuntimeException('Re-offer migration failed: time_set_version '.$table);
				$added=true;
			}
			if($wpdb->get_row("SHOW INDEX FROM {$table} WHERE Key_name='request_teacher'")){
				if($wpdb->query("ALTER TABLE {$table} DROP INDEX request_teacher")===false)throw new \RuntimeException('Re-offer migration failed: drop request_teacher '.$table);
			}
			if(!self::has_index($table,'request_teacher_version',true)){
				if($wpdb->query("ALTER TABLE {$table} ADD UNIQUE KEY request_teacher_version(booking_request_id,teacher_id,time_set_version)")===false)throw new \RuntimeException('Re-offer migration failed: add request_teacher_version '.$table);
			}
			// Backfill only the first time the column is introduced. A repair after a
			// rehearsal recreated the old key must never rewrite live version history.
			if($added&&$wpdb->query("UPDATE {$table} x SET time_set_version=COALESCE((SELECT MAX(rt.version) FROM {$p}booking_request_requested_times rt WHERE rt.booking_request_id=x.booking_request_id),1)")===false)throw new \RuntimeException('Re-offer migration backfill failed: '.$table);
		}
	}
	/**
	 * A rehearsal that re-runs 075 after the re-offer migration (or any partial repair) can recreate the
	 * old single-version key through dbDelta. The next upgrade converges instead of
	 * failing closed on a schema that no longer matches the ledger.
	 */
	private static function booking_reoffer_lift_needs_repair():bool{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array($p.'booking_allocation_offers',$p.'booking_request_teacher_declines') as $table){
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)continue;
			if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'time_set_version'")===null)return true;
			if($wpdb->get_row("SHOW INDEX FROM {$table} WHERE Key_name='request_teacher'")!==null)return true;
			if(!self::has_index($table,'request_teacher_version',true))return true;
		}
		return false;
	}
	private static function verify_booking_reoffer_lift_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array($p.'booking_allocation_offers',$p.'booking_request_teacher_declines') as $table){
			$row=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'time_set_version'");
			$type=$row?strtolower((string)$row->Type):'';
			if(!$row||!in_array($type,array('int(10) unsigned','int unsigned'),true))throw new \RuntimeException('Migration verification failed: time_set_version '.$table);
			if(!self::has_index($table,'request_teacher_version',true))throw new \RuntimeException('Migration verification failed: re-offer unique key '.$table);
			if(self::has_index($table,'request_teacher',true))throw new \RuntimeException('Migration verification failed: the old request_teacher key must be retired '.$table);
			$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE time_set_version<1");
			if($invalid!==0)throw new \RuntimeException('Migration verification failed: invalid time-set version '.$table);
		}
	}

	/**
	 * Phase 2A.2-V provider-neutral Google Calendar & Meet integration storage.
	 *
	 * Additive only: it creates integration metadata storage and performs no backfill, infers no
	 * connection, projection, mapping or provider event, writes no canonical Lesson/schedule/delivery
	 * row, and makes no external call. No column of this phase may name a provider object, a raw
	 * provider key or a plaintext credential: every provider reference is stored as a keyed digest and
	 * every reusable credential as an authenticated ciphertext with a key and cipher version.
	 */
	/**
	 * Schema 068: Delnavazan-owned Google Workspace classroom authority.
	 *
	 * Additive only. It creates the organizer connection, classroom, sealed reference, recording,
	 * attendance and alert storage. It does not read or revoke a Teacher's legacy Google grant.
	 */
	private static function install_google_meet_classroom_authority():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}meet_workspace_connections (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				organizer_email varchar(254) NOT NULL,
				connection_state varchar(16) NOT NULL,
				connection_version int unsigned NOT NULL,
				active_slot tinyint unsigned NULL,
				scope_snapshot varchar(512) NOT NULL,
				consent_version varchar(48) NOT NULL,
				identity_digest char(64) NULL,
				identity_state varchar(16) NOT NULL DEFAULT 'unverified',
				failure_reason_code varchar(64) NULL,
				authorized_at datetime NULL,
				connected_at datetime NULL,
				last_checked_at datetime NULL,
				disconnected_at datetime NULL,
				revoked_at datetime NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				updated_at datetime NOT NULL,
				updated_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY active_slot (active_slot),
				KEY connection_state (connection_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_workspace_credentials (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				connection_id bigint unsigned NOT NULL,
				credential_sequence int unsigned NOT NULL,
				state varchar(16) NOT NULL,
				key_version varchar(32) NOT NULL,
				cipher_version varchar(32) NOT NULL,
				nonce varchar(64) NOT NULL,
				ciphertext text NOT NULL,
				valid_until_utc datetime NULL,
				quarantined_at datetime NULL,
				quarantine_reason_code varchar(64) NULL,
				revoked_at datetime NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY connection_sequence (connection_id,credential_sequence),
				KEY connection_credential (connection_id,state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_workspace_authorizations (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				connection_id bigint unsigned NOT NULL,
				principal_user_id bigint unsigned NOT NULL,
				client_reference varchar(64) NOT NULL,
				redirect_uri varchar(255) NOT NULL,
				scope_snapshot varchar(512) NOT NULL,
				state_digest char(64) NOT NULL,
				verifier_digest char(64) NOT NULL,
				authorization_state varchar(16) NOT NULL,
				issued_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				consumed_at datetime NULL,
				consumption_result varchar(32) NULL,
				failure_reason_code varchar(64) NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY state_digest (state_digest),
				KEY connection_authorization (connection_id,authorization_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_classrooms (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				lesson_id bigint unsigned NULL,
				schedule_version_id bigint unsigned NULL,
				booking_confirmation_id bigint unsigned NULL,
				classroom_kind varchar(32) NOT NULL,
				teacher_id bigint unsigned NOT NULL,
				student_id bigint unsigned NOT NULL,
				teacher_email_digest char(64) NOT NULL,
				student_email_digest char(64) NULL,
				organizer_email varchar(254) NOT NULL,
				calendar_id varchar(254) NOT NULL,
				event_id_digest char(64) NULL,
				space_name varchar(191) NULL,
				meet_uri_digest char(64) NULL,
				conference_record_name varchar(200) NULL,
				classroom_state varchar(16) NOT NULL,
				active_slot tinyint unsigned NULL,
				recording_state varchar(16) NOT NULL,
				recording_consent_digest char(64) NULL,
				recording_consent_at datetime NULL,
				cohost_state varchar(24) NOT NULL DEFAULT 'pending',
				cohost_verified_at datetime NULL,
				cohost_error_code varchar(64) NULL,
				cohost_error_detail varchar(255) NULL,
				cohost_attempt_count int unsigned NOT NULL DEFAULT 0,
				cohost_next_attempt_at datetime NULL,
				cohost_exception_state varchar(24) NULL,
				cohost_exception_approved_by bigint unsigned NULL,
				cohost_exception_approved_at datetime NULL,
				cohost_exception_reason varchar(255) NULL,
				starts_at_utc datetime NOT NULL,
				ends_at_utc datetime NOT NULL,
				schedule_timezone varchar(64) NOT NULL,
				version int unsigned NOT NULL,
				failure_reason_code varchar(64) NULL,
				last_provider_response_code int NULL,
				cancelled_at datetime NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				updated_at datetime NOT NULL,
				updated_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY lesson_active (lesson_id,active_slot),
				UNIQUE KEY booking_active (booking_confirmation_id,active_slot),
				KEY classroom_state (classroom_state,starts_at_utc),
				KEY recording_due (classroom_state,ends_at_utc,recording_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_classroom_references (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				classroom_id bigint unsigned NOT NULL,
				state varchar(16) NOT NULL,
				key_version varchar(32) NOT NULL,
				cipher_version varchar(32) NOT NULL,
				nonce varchar(64) NOT NULL,
				ciphertext text NOT NULL,
				active_slot tinyint unsigned NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				retired_at datetime NULL,
				retired_by bigint unsigned NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY classroom_active (classroom_id,active_slot),
				KEY classroom_reference (classroom_id,state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_classroom_events (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				classroom_id bigint unsigned NULL,
				operation varchar(32) NOT NULL,
				command_digest char(64) NOT NULL,
				result_state varchar(32) NOT NULL,
				reason_code varchar(64) NULL,
				provider_http_status int NULL,
				provider_error_class varchar(64) NULL,
				provider_detail varchar(255) NULL,
				payload_digest char(64) NOT NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY command_digest (command_digest),
				KEY classroom_operation (classroom_id,operation)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_conference_records (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				classroom_id bigint unsigned NOT NULL,
				conference_record_name varchar(200) NOT NULL,
				space_name varchar(191) NULL,
				start_time datetime NULL,
				end_time datetime NULL,
				recording_expected tinyint NOT NULL DEFAULT 0,
				confirmation_version int unsigned NULL,
				discovered_at datetime NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY conference_record_name (conference_record_name),
				KEY classroom_record (classroom_id,start_time)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_recording_artifacts (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				classroom_id bigint unsigned NOT NULL,
				conference_record_id bigint unsigned NOT NULL,
				recording_name varchar(255) NOT NULL,
				state varchar(24) NOT NULL,
				drive_file_id varchar(200) NULL,
				export_uri_digest char(64) NULL,
				start_time datetime NULL,
				end_time datetime NULL,
				file_verified_at datetime NULL,
				playback_verified_at datetime NULL,
				publicly_shared tinyint NOT NULL DEFAULT 0,
				privacy_state varchar(24) NOT NULL DEFAULT 'unverified',
				privacy_checked_at datetime NULL,
				privacy_error_code varchar(64) NULL,
				privacy_error_detail varchar(255) NULL,
				consent_snapshot_digest char(64) NULL,
				failure_reason_code varchar(64) NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY recording_name (recording_name),
				KEY classroom_artifact (classroom_id,state),
				KEY verified_artifact (playback_verified_at)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_recording_access_events (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				lesson_id bigint unsigned NOT NULL,
				classroom_id bigint unsigned NOT NULL,
				artifact_id bigint unsigned NULL,
				actor_user_id bigint unsigned NOT NULL,
				actor_role varchar(24) NOT NULL,
				access_purpose varchar(32) NOT NULL,
				capability_code varchar(64) NULL,
				reason_code varchar(64) NULL,
				reason_text varchar(255) NULL,
				decision varchar(16) NOT NULL,
				denial_reason varchar(64) NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				KEY lesson_time (lesson_id,created_at),
				KEY actor_time (actor_user_id,created_at)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_participant_sessions (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				classroom_id bigint unsigned NOT NULL,
				conference_record_id bigint unsigned NOT NULL,
				participant_name varchar(191) NOT NULL,
				participant_type varchar(24) NOT NULL,
				participant_account_digest char(64) NOT NULL,
				participant_session_name varchar(255) NOT NULL,
				join_at_utc datetime NULL,
				leave_at_utc datetime NULL,
				observed_at datetime NOT NULL,
				mapped_role varchar(16) NULL,
				mapped_participant_id bigint unsigned NULL,
				mapping_state varchar(32) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY participant_session_name (participant_session_name),
				KEY classroom_session (classroom_id,join_at_utc),
				KEY account_lookup (participant_account_digest,mapping_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_recording_alerts (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				classroom_id bigint unsigned NOT NULL,
				alert_code varchar(64) NOT NULL,
				detail_code varchar(64) NOT NULL,
				detail_text varchar(255) NULL,
				state varchar(16) NOT NULL,
				created_at datetime NOT NULL,
				acknowledged_at datetime NULL,
				acknowledged_by bigint unsigned NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY open_alert (classroom_id,alert_code,state),
				KEY alert_state (state,id)
			) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Google Meet classroom migration failed: ' . $wpdb->last_error); }
	}

	/** Fail closed unless the organizer classroom storage is exactly as designed. */
	private static function verify_google_meet_classroom_authority_schema():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$spec = array(
			'meet_workspace_connections' => array('uid','organizer_email','connection_state','connection_version','active_slot','scope_snapshot','consent_version','identity_digest','identity_state','failure_reason_code','authorized_at','connected_at','last_checked_at','disconnected_at','revoked_at'),
			'meet_workspace_credentials' => array('uid','connection_id','credential_sequence','state','key_version','cipher_version','nonce','ciphertext','valid_until_utc','quarantined_at','quarantine_reason_code','revoked_at'),
			'meet_workspace_authorizations' => array('uid','connection_id','principal_user_id','client_reference','redirect_uri','scope_snapshot','state_digest','verifier_digest','authorization_state','issued_at','expires_at','consumed_at','consumption_result','failure_reason_code'),
			'meet_classrooms' => array('uid','lesson_id','schedule_version_id','booking_confirmation_id','classroom_kind','teacher_id','student_id','teacher_email_digest','student_email_digest','organizer_email','calendar_id','event_id_digest','space_name','meet_uri_digest','conference_record_name','classroom_state','active_slot','recording_state','recording_consent_digest','recording_consent_at','cohost_state','cohost_verified_at','cohost_error_code','cohost_error_detail','cohost_attempt_count','cohost_next_attempt_at','cohost_exception_state','cohost_exception_approved_by','cohost_exception_approved_at','cohost_exception_reason','starts_at_utc','ends_at_utc','schedule_timezone','version','failure_reason_code','last_provider_response_code','cancelled_at'),
			'meet_classroom_references' => array('uid','classroom_id','state','key_version','cipher_version','nonce','ciphertext','active_slot','created_at','created_by','retired_at','retired_by'),
			'meet_classroom_events' => array('uid','classroom_id','operation','command_digest','result_state','reason_code','provider_http_status','provider_error_class','provider_detail','payload_digest','created_at','created_by'),
			'meet_conference_records' => array('uid','classroom_id','conference_record_name','space_name','start_time','end_time','recording_expected','confirmation_version','discovered_at','created_at'),
			'meet_recording_artifacts' => array('uid','classroom_id','conference_record_id','recording_name','state','drive_file_id','export_uri_digest','start_time','end_time','file_verified_at','playback_verified_at','publicly_shared','privacy_state','privacy_checked_at','privacy_error_code','privacy_error_detail','consent_snapshot_digest','failure_reason_code','created_at','updated_at'),
			'meet_recording_access_events' => array('uid','lesson_id','classroom_id','artifact_id','actor_user_id','actor_role','access_purpose','capability_code','reason_code','reason_text','decision','denial_reason','created_at'),
			'meet_participant_sessions' => array('uid','classroom_id','conference_record_id','participant_name','participant_type','participant_account_digest','participant_session_name','join_at_utc','leave_at_utc','observed_at','mapped_role','mapped_participant_id','mapping_state','created_at'),
			'meet_recording_alerts' => array('uid','classroom_id','alert_code','detail_code','detail_text','state','created_at','acknowledged_at','acknowledged_by'),
		);
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) );
			if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: Meet classroom storage must use InnoDB: '.$table);
			foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			foreach ( array('access_token','refresh_token','client_secret','authorization_code','raw_payload','provider_payload') as $forbidden ) if ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '%{$forbidden}%'" ) ) throw new \RuntimeException('Migration verification failed: Meet classroom storage must not persist plaintext provider secrets: '.$table.'.'.$forbidden);
		}
		foreach ( array(
			array('meet_workspace_connections','uid',true,array('uid')),
			array('meet_workspace_connections','active_slot',true,array('active_slot')),
			array('meet_workspace_credentials','connection_sequence',true,array('connection_id','credential_sequence')),
			array('meet_workspace_authorizations','state_digest',true,array('state_digest')),
			array('meet_classrooms','lesson_active',true,array('lesson_id','active_slot')),
			array('meet_classrooms','booking_active',true,array('booking_confirmation_id','active_slot')),
			array('meet_classroom_references','classroom_active',true,array('classroom_id','active_slot')),
			array('meet_classroom_events','command_digest',true,array('command_digest')),
			array('meet_conference_records','conference_record_name',true,array('conference_record_name')),
			array('meet_recording_artifacts','recording_name',true,array('recording_name')),
			array('meet_recording_access_events','uid',true,array('uid')),
			array('meet_participant_sessions','participant_session_name',true,array('participant_session_name')),
			array('meet_recording_alerts','open_alert',true,array('classroom_id','alert_code','state')),
		) as $index ) if ( ! self::has_index( $p.$index[0], $index[1], $index[2] ) ) throw new \RuntimeException('Migration verification failed: Meet classroom index '.$index[1]);
		foreach ( array('meet_classroom_events','meet_recording_access_events') as $table ) foreach ( array('updated_at','updated_by') as $mutable ) if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '{$mutable}'") ) throw new \RuntimeException('Migration verification failed: Meet classroom evidence must be append-only: '.$table.'.'.$mutable);
		foreach ( array(
			array('meet_workspace_authorizations','state_digest'),array('meet_workspace_authorizations','verifier_digest'),
			array('meet_classrooms','event_id_digest'),array('meet_classrooms','meet_uri_digest'),
			array('meet_classroom_events','command_digest'),array('meet_classroom_events','payload_digest'),
			array('meet_participant_sessions','participant_account_digest'),
		) as $shape ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");
			if ( ! $row || strtolower( $row->Type ) !== 'char(64)' ) throw new \RuntimeException('Migration verification failed: Meet classroom digest structure '.$shape[0].'.'.$shape[1]);
		}
		foreach ( array('key_version'=>'varchar(32)','cipher_version'=>'varchar(32)','nonce'=>'varchar(64)','ciphertext'=>'text') as $column => $type ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}meet_workspace_credentials LIKE '{$column}'");
			if ( ! $row || strtolower( $row->Type ) !== $type || $row->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: Meet credential column '.$column);
		}
	}

	/** Schema 62 / migration 094: durable occurrence stamp for Meet conference evidence. */
	private static function install_meet_conference_occurrence_binding():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_meet_conference_records';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)return;
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'confirmation_version'")){
			if($wpdb->query("ALTER TABLE {$table} ADD COLUMN confirmation_version int unsigned NULL AFTER recording_expected")===false)throw new \RuntimeException('Meet conference occurrence migration failed: '.$wpdb->last_error);
		}
	}

	private static function verify_meet_conference_occurrence_binding():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_meet_conference_records';
		$row=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'confirmation_version'");
		if(!$row||$row->Null!=='YES'||preg_match('/^int(\(\d+\))? unsigned$/i',(string)$row->Type)!==1)throw new \RuntimeException('Migration verification failed: meet_conference_records.confirmation_version');
	}

	/** Schema 63 / migration 098: structured occupant detail for a `conflicted` continuation hold. */
	private static function install_post_intro_slot_conflict():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_canonical_continuation_reservations';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)return;
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'conflict_detail'")){
			if($wpdb->query("ALTER TABLE {$table} ADD COLUMN conflict_detail varchar(500) NULL AFTER state")===false)throw new \RuntimeException('Post-intro slot conflict migration failed: '.$wpdb->last_error);
		}
	}

	private static function verify_post_intro_slot_conflict():void{
		global $wpdb; $table=$wpdb->prefix.'dzn_canonical_continuation_reservations';
		$row=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'conflict_detail'");
		if(!$row||$row->Null!=='YES'||preg_match('/^varchar\(500\)$/i',(string)$row->Type)!==1)throw new \RuntimeException('Migration verification failed: canonical_continuation_reservations.conflict_detail');
	}

	/** Schema 64 / migration 099: waiting-list ledger for retired unmatched coordination requests. */
	private static function install_booking_waiting_list():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		dbDelta(self::dbdelta_sql("CREATE TABLE {$p}booking_request_waiting_entries (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,booking_request_id bigint unsigned NOT NULL,retired_reason_code varchar(64) NOT NULL,retired_by bigint unsigned NULL,retired_at datetime NOT NULL,original_requested_time_id bigint unsigned NULL,original_local_date date NULL,original_local_start_time time NULL,original_timezone varchar(64) NULL,original_duration_minutes smallint unsigned NULL,original_buffer_minutes smallint unsigned NULL,no_match_notify_at datetime NULL,no_match_notified_at datetime NULL,reactivated_at datetime NULL,reactivated_by bigint unsigned NULL,state varchar(32) NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY booking_request_id(booking_request_id),KEY dispatch_waiting(state,no_match_notify_at)) ENGINE=InnoDB $c"));
		if($wpdb->last_error!=='')throw new \RuntimeException('Waiting list migration failed: '.$wpdb->last_error);
		self::verify_booking_waiting_list_schema();
	}

	private static function verify_booking_waiting_list_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$table=$p.'booking_request_waiting_entries';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: missing booking_request_waiting_entries');
		foreach(array('uid','booking_request_id','retired_reason_code','retired_by','retired_at','original_requested_time_id','original_local_date','original_local_start_time','original_timezone','original_duration_minutes','original_buffer_minutes','no_match_notify_at','no_match_notified_at','reactivated_at','reactivated_by','state','created_at','updated_at')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: booking_request_waiting_entries.'.$column);
		foreach(array(array('uid',true,array('uid')),array('booking_request_id',true,array('booking_request_id')),array('dispatch_waiting',false,array('state','no_match_notify_at')))as$index)if(!self::has_index_columns($table,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: waiting list index '.$index[0]);
	}

	private static function install_post_intro_recovery_diagnostics():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}post_intro_recovery_attempts (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,preparation_id bigint unsigned NULL,booking_request_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NULL,actor_type varchar(24) NOT NULL,actor_id bigint unsigned NOT NULL,attempted_at datetime NOT NULL,step varchar(48) NOT NULL,reason_code varchar(64) NULL,explanation varchar(500) NULL,affected_references varchar(1000) NULL,recovery_action varchar(48) NULL,result varchar(24) NOT NULL,correlation_id char(26) NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY request_time(booking_request_id,attempted_at),KEY prep_time(preparation_id,attempted_at),KEY correlation(correlation_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}booking_request_intro_occurrence_attestations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,booking_request_id bigint unsigned NOT NULL,confirmation_id bigint unsigned NOT NULL,intro_lesson_id bigint unsigned NULL,teacher_id bigint unsigned NOT NULL,actor_type varchar(24) NOT NULL,actor_id bigint unsigned NOT NULL,schedule_timezone varchar(64) NOT NULL,local_wall_date date NOT NULL,local_wall_time time NOT NULL,starts_at_utc datetime NOT NULL,ends_at_utc datetime NOT NULL,note varchar(500) NULL,evidence_reference_digest char(64) NOT NULL,recorded_at datetime NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY booking_request_id(booking_request_id),KEY confirmation(confirmation_id)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Post-intro recovery diagnostics migration failed: table creation'); }
		self::verify_post_intro_recovery_diagnostics();
	}

	private static function verify_post_intro_recovery_diagnostics():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$tables=array(
			'post_intro_recovery_attempts'=>array('uid','preparation_id','booking_request_id','enrolment_id','actor_type','actor_id','attempted_at','step','reason_code','explanation','affected_references','recovery_action','result','correlation_id','created_at'),
			'booking_request_intro_occurrence_attestations'=>array('uid','booking_request_id','confirmation_id','intro_lesson_id','teacher_id','actor_type','actor_id','schedule_timezone','local_wall_date','local_wall_time','starts_at_utc','ends_at_utc','note','evidence_reference_digest','recorded_at','created_at'),
		);
		foreach($tables as $table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: post-intro recovery table must use InnoDB: '.$table);foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);}
	}

	private static function install_google_calendar_meet_provider_integration():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}integration_connections (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				provider_code varchar(32) NOT NULL,
				teacher_id bigint unsigned NOT NULL,
				lifecycle_sequence int unsigned NOT NULL,
				connection_state varchar(16) NOT NULL,
				connection_version int unsigned NOT NULL,
				active_slot tinyint unsigned NULL,
				scope_snapshot varchar(255) NULL,
				consent_version varchar(48) NULL,
				identity_digest char(64) NULL,
				identity_state varchar(16) NOT NULL DEFAULT 'unverified',
				failure_reason_code varchar(64) NULL,
				authorized_at datetime NULL,
				connected_at datetime NULL,
				disconnected_at datetime NULL,
				revoked_at datetime NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				updated_at datetime NOT NULL,
				updated_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY teacher_sequence (provider_code,teacher_id,lifecycle_sequence),
				UNIQUE KEY active_connection (provider_code,teacher_id,active_slot),
				KEY teacher_connection (teacher_id,connection_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}integration_credentials (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				connection_id bigint unsigned NOT NULL,
				credential_sequence int unsigned NOT NULL,
				state varchar(16) NOT NULL,
				key_version varchar(32) NOT NULL,
				cipher_version varchar(32) NOT NULL,
				nonce varchar(64) NOT NULL,
				ciphertext text NOT NULL,
				valid_until_utc datetime NULL,
				quarantined_at datetime NULL,
				quarantine_reason_code varchar(64) NULL,
				revoked_at datetime NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY connection_sequence (connection_id,credential_sequence),
				KEY connection_credential (connection_id,state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}integration_oauth_authorizations (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				provider_code varchar(32) NOT NULL,
				teacher_id bigint unsigned NOT NULL,
				connection_id bigint unsigned NOT NULL,
				principal_user_id bigint unsigned NOT NULL,
				client_reference varchar(64) NOT NULL,
				redirect_uri varchar(255) NOT NULL,
				scope_snapshot varchar(255) NOT NULL,
				state_digest char(64) NOT NULL,
				verifier_digest char(64) NOT NULL,
				authorization_state varchar(16) NOT NULL,
				issued_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				consumed_at datetime NULL,
				consumption_result varchar(32) NULL,
				failure_reason_code varchar(64) NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY state_digest (state_digest),
				KEY connection_authorization (connection_id,authorization_state),
				KEY teacher_authorization (provider_code,teacher_id,authorization_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}provider_identity_mappings (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				connection_id bigint unsigned NULL,
				provider_code varchar(32) NOT NULL,
				teacher_id bigint unsigned NOT NULL,
				subject_digest char(64) NOT NULL,
				mapping_state varchar(16) NOT NULL,
				mapping_version int unsigned NOT NULL,
				active_slot tinyint unsigned NULL,
				superseded_by_mapping_id bigint unsigned NULL,
				provenance_digest char(64) NOT NULL,
				evidence_reference_digest char(64) NOT NULL,
				verified_at datetime NULL,
				revoked_at datetime NULL,
				recorded_at datetime NOT NULL,
				recorded_by bigint unsigned NOT NULL,
				updated_at datetime NOT NULL,
				updated_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY provider_subject (provider_code,subject_digest,active_slot),
				KEY teacher_identity (teacher_id,mapping_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}provider_calendar_event_mappings (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				connection_id bigint unsigned NOT NULL,
				provider_code varchar(32) NOT NULL,
				lesson_id bigint unsigned NOT NULL,
				schedule_version_id bigint unsigned NOT NULL,
				event_digest char(64) NOT NULL,
				projection_state varchar(16) NOT NULL,
				mapping_version int unsigned NOT NULL,
				active_slot tinyint unsigned NULL,
				superseded_by_mapping_id bigint unsigned NULL,
				starts_at_utc datetime NOT NULL,
				ends_at_utc datetime NOT NULL,
				schedule_timezone varchar(64) NOT NULL,
				local_wall_date date NOT NULL,
				local_wall_time time NOT NULL,
				provider_occurred_at_utc datetime NOT NULL,
				projection_command_id bigint unsigned NULL,
				revoked_at datetime NULL,
				recorded_at datetime NOT NULL,
				recorded_by bigint unsigned NOT NULL,
				updated_at datetime NOT NULL,
				updated_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY lesson_version (lesson_id,schedule_version_id,active_slot),
				UNIQUE KEY provider_event (provider_code,event_digest,active_slot),
				KEY calendar_lesson (lesson_id,projection_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}provider_meeting_mappings (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				connection_id bigint unsigned NOT NULL,
				provider_code varchar(32) NOT NULL,
				lesson_id bigint unsigned NOT NULL,
				schedule_version_id bigint unsigned NOT NULL,
				conference_digest char(64) NOT NULL,
				join_uri_digest char(64) NOT NULL,
				projection_state varchar(16) NOT NULL,
				mapping_version int unsigned NOT NULL,
				active_slot tinyint unsigned NULL,
				superseded_by_mapping_id bigint unsigned NULL,
				starts_at_utc datetime NOT NULL,
				ends_at_utc datetime NOT NULL,
				schedule_timezone varchar(64) NOT NULL,
				local_wall_date date NOT NULL,
				local_wall_time time NOT NULL,
				provider_occurred_at_utc datetime NOT NULL,
				projection_command_id bigint unsigned NULL,
				revoked_at datetime NULL,
				recorded_at datetime NOT NULL,
				recorded_by bigint unsigned NOT NULL,
				updated_at datetime NOT NULL,
				updated_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY lesson_version (lesson_id,schedule_version_id,active_slot),
				UNIQUE KEY provider_conference (provider_code,conference_digest,active_slot),
				KEY meeting_lesson (lesson_id,projection_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}provider_ingest_events (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				connection_id bigint unsigned NULL,
				provider_code varchar(32) NOT NULL,
				provider_event_key_digest char(64) NOT NULL,
				event_fact_digest char(64) NOT NULL,
				lesson_id bigint unsigned NULL,
				schedule_version_id bigint unsigned NULL,
				participant_role varchar(16) NOT NULL,
				provider_account_digest char(64) NOT NULL,
				event_sequence int unsigned NOT NULL,
				join_at_utc datetime NULL,
				leave_at_utc datetime NULL,
				occurred_at datetime NOT NULL,
				received_at datetime NOT NULL,
				processing_state varchar(16) NOT NULL,
				reason_code varchar(64) NULL,
				conflicting_fact_digest char(64) NULL,
				transport varchar(32) NOT NULL,
				proof_reference_digest char(64) NOT NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY provider_event (provider_code,provider_event_key_digest),
				UNIQUE KEY event_sequence (provider_code,event_sequence),
				KEY lesson_event (lesson_id,processing_state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}provider_ingest_outcomes (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				provider_ingest_event_id bigint unsigned NOT NULL,
				provider_code varchar(32) NOT NULL,
				provider_event_key_digest char(64) NOT NULL,
				handoff_attempt int unsigned NOT NULL,
				outcome varchar(16) NOT NULL,
				reason_code varchar(64) NULL,
				intake_result_digest char(64) NULL,
				recorded_at datetime NOT NULL,
				recorded_by bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY handoff_sequence (provider_ingest_event_id,handoff_attempt),
				KEY event_outcome (provider_ingest_event_id,outcome)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}provider_event_conflicts (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				provider_ingest_event_id bigint unsigned NULL,
				provider_code varchar(32) NOT NULL,
				provider_event_key_digest char(64) NOT NULL,
				conflict_kind varchar(32) NOT NULL,
				conflicting_fact_digest char(64) NOT NULL,
				lesson_id bigint unsigned NULL,
				schedule_version_id bigint unsigned NULL,
				observed_at datetime NOT NULL,
				recorded_at datetime NOT NULL,
				recorded_by bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY conflict_identity (provider_code,provider_event_key_digest,conflicting_fact_digest),
				KEY lesson_conflict (lesson_id,conflict_kind)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}provider_integration_commands (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				command_domain varchar(48) NOT NULL,
				operation varchar(48) NOT NULL,
				command_key_digest char(64) NOT NULL,
				command_payload_digest char(64) NOT NULL,
				provider_code varchar(32) NOT NULL,
				teacher_id bigint unsigned NULL,
				connection_id bigint unsigned NULL,
				lesson_id bigint unsigned NULL,
				schedule_version_id bigint unsigned NULL,
				mapping_id bigint unsigned NULL,
				result_state varchar(32) NOT NULL,
				result_id bigint unsigned NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY command_key_digest (command_key_digest),
				KEY teacher_operation (teacher_id,operation),
				KEY lesson_operation (lesson_id,operation)
			) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed: ' . $wpdb->last_error); }
	}

	/**
	 * Fail closed unless the Phase-V integration storage is exactly as designed.
	 *
	 * The verifier rejects any provider-specific column or plaintext credential column on integration
	 * storage, a missing credential key/cipher version, a mutable column on the append-only evidence
	 * tables, a malformed digest column, a missing unique index, a non-transactional engine, and any
	 * extra table claiming a Phase-V prefix.
	 */
	private static function verify_google_calendar_meet_provider_integration_schema():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$spec = array(
			'integration_connections' => array('uid','provider_code','teacher_id','lifecycle_sequence','connection_state','connection_version','active_slot','scope_snapshot','consent_version','identity_digest','identity_state','failure_reason_code','authorized_at','connected_at','disconnected_at','revoked_at'),
			'integration_credentials' => array('uid','connection_id','credential_sequence','state','key_version','cipher_version','nonce','ciphertext','valid_until_utc','quarantined_at','quarantine_reason_code','revoked_at'),
			'integration_oauth_authorizations' => array('uid','provider_code','teacher_id','connection_id','principal_user_id','client_reference','redirect_uri','scope_snapshot','state_digest','verifier_digest','authorization_state','issued_at','expires_at','consumed_at','consumption_result','failure_reason_code'),
			'provider_identity_mappings' => array('uid','connection_id','provider_code','teacher_id','subject_digest','mapping_state','mapping_version','active_slot','superseded_by_mapping_id','provenance_digest','evidence_reference_digest','verified_at','revoked_at','recorded_at','recorded_by'),
			'provider_calendar_event_mappings' => array('uid','connection_id','provider_code','lesson_id','schedule_version_id','event_digest','projection_state','mapping_version','active_slot','superseded_by_mapping_id','starts_at_utc','ends_at_utc','schedule_timezone','local_wall_date','local_wall_time','provider_occurred_at_utc','projection_command_id','revoked_at'),
			'provider_meeting_mappings' => array('uid','connection_id','provider_code','lesson_id','schedule_version_id','conference_digest','join_uri_digest','projection_state','mapping_version','active_slot','superseded_by_mapping_id','starts_at_utc','ends_at_utc','schedule_timezone','local_wall_date','local_wall_time','provider_occurred_at_utc','projection_command_id','revoked_at'),
			'provider_ingest_events' => array('uid','connection_id','provider_code','provider_event_key_digest','event_fact_digest','lesson_id','schedule_version_id','participant_role','provider_account_digest','event_sequence','join_at_utc','leave_at_utc','occurred_at','received_at','processing_state','reason_code','conflicting_fact_digest','transport','proof_reference_digest'),
			'provider_ingest_outcomes' => array('uid','provider_ingest_event_id','provider_code','provider_event_key_digest','handoff_attempt','outcome','reason_code','intake_result_digest','recorded_at','recorded_by'),
			'provider_event_conflicts' => array('uid','provider_ingest_event_id','provider_code','provider_event_key_digest','conflict_kind','conflicting_fact_digest','lesson_id','schedule_version_id','observed_at','recorded_at','recorded_by'),
			'provider_integration_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','provider_code','teacher_id','connection_id','lesson_id','schedule_version_id','mapping_id','result_state','result_id'),
		);
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) );
			if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: integration storage must use InnoDB: '.$table);
			foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			// Provider neutrality: no provider-specific object column and no plaintext credential column
			// may exist anywhere in integration storage.
			foreach ( array('google','stripe','paypal','zoom','teams','raw_payload','payload_json','access_token','refresh_token','client_secret','password') as $forbidden ) if ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '%{$forbidden}%'" ) ) throw new \RuntimeException('Migration verification failed: integration storage must stay provider-neutral and digest-only: '.$table.'.'.$forbidden);
		}
		// Exactly the declared storage: an extra table claiming a Phase-V prefix is refused.
		$owned = array(); foreach ( array_keys( $spec ) as $declared ) $owned[ $p . $declared ] = true;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $p . '%' ) ) as $existing ) {
			$existing = (string) $existing;
			foreach ( array( $p . 'integration_', $p . 'provider_identity_', $p . 'provider_calendar_', $p . 'provider_meeting_', $p . 'provider_ingest_', $p . 'provider_event_', $p . 'provider_integration_' ) as $prefix ) {
				if ( str_starts_with( $existing, $prefix ) && ! isset( $owned[ $existing ] ) ) throw new \RuntimeException('Migration verification failed: unexpected integration storage '.$existing);
			}
		}
		// Append-only provider evidence must never carry a mutable column.
		foreach ( array('provider_ingest_events','provider_ingest_outcomes','provider_event_conflicts','provider_integration_commands') as $table ) {
			foreach ( array('updated_at','updated_by','status','state') as $mutable ) if ( $wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '{$mutable}'") ) throw new \RuntimeException('Migration verification failed: provider evidence must be append-only: '.$table.'.'.$mutable);
		}
		// Every provider reference and every command fact is an exact, non-null keyed digest.
		foreach ( array(
			array('integration_oauth_authorizations','state_digest'),array('integration_oauth_authorizations','verifier_digest'),
			array('provider_identity_mappings','subject_digest'),array('provider_identity_mappings','provenance_digest'),array('provider_identity_mappings','evidence_reference_digest'),
			array('provider_calendar_event_mappings','event_digest'),array('provider_meeting_mappings','conference_digest'),array('provider_meeting_mappings','join_uri_digest'),
			array('provider_ingest_events','provider_event_key_digest'),array('provider_ingest_events','event_fact_digest'),array('provider_ingest_events','provider_account_digest'),
			array('provider_ingest_events','proof_reference_digest'),array('provider_ingest_outcomes','provider_event_key_digest'),
			array('provider_event_conflicts','provider_event_key_digest'),array('provider_event_conflicts','conflicting_fact_digest'),
			array('provider_integration_commands','command_key_digest'),array('provider_integration_commands','command_payload_digest'),
		) as $shape ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");
			if ( ! $row || strtolower( $row->Type ) !== 'char(64)' || $row->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: integration digest structure '.$shape[0].'.'.$shape[1]);
		}
		// An identity digest is nullable until a consent flow has actually been validated, but the
		// credential key and cipher versions are never optional.
		$identity = $wpdb->get_row("SHOW COLUMNS FROM {$p}integration_connections LIKE 'identity_digest'");
		if ( ! $identity || $identity->Null !== 'YES' ) throw new \RuntimeException('Migration verification failed: connection identity digest must start unset');
		foreach ( array('key_version'=>'varchar(32)','cipher_version'=>'varchar(32)','nonce'=>'varchar(64)','ciphertext'=>'text') as $column => $type ) {
			$row = $wpdb->get_row("SHOW COLUMNS FROM {$p}integration_credentials LIKE '{$column}'");
			if ( ! $row || strtolower( $row->Type ) !== $type || $row->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: credential column '.$column);
		}
		foreach ( array(
			array('integration_connections','teacher_sequence',true,array('provider_code','teacher_id','lifecycle_sequence')),
			array('integration_connections','active_connection',true,array('provider_code','teacher_id','active_slot')),
			array('integration_credentials','connection_sequence',true,array('connection_id','credential_sequence')),
			array('integration_oauth_authorizations','state_digest',true,array('state_digest')),
			array('integration_oauth_authorizations','connection_authorization',false,array('connection_id','authorization_state')),
			array('provider_identity_mappings','provider_subject',true,array('provider_code','subject_digest','active_slot')),
			array('provider_calendar_event_mappings','lesson_version',true,array('lesson_id','schedule_version_id','active_slot')),
			array('provider_calendar_event_mappings','provider_event',true,array('provider_code','event_digest','active_slot')),
			array('provider_meeting_mappings','lesson_version',true,array('lesson_id','schedule_version_id','active_slot')),
			array('provider_meeting_mappings','provider_conference',true,array('provider_code','conference_digest','active_slot')),
			array('provider_ingest_events','provider_event',true,array('provider_code','provider_event_key_digest')),
			array('provider_ingest_events','event_sequence',true,array('provider_code','event_sequence')),
			array('provider_ingest_outcomes','handoff_sequence',true,array('provider_ingest_event_id','handoff_attempt')),
			array('provider_ingest_outcomes','event_outcome',false,array('provider_ingest_event_id','outcome')),
			array('provider_event_conflicts','conflict_identity',true,array('provider_code','provider_event_key_digest','conflicting_fact_digest')),
			array('provider_integration_commands','command_key_digest',true,array('command_key_digest')),
			array('provider_calendar_event_mappings','calendar_lesson',false,array('lesson_id','projection_state')),
			array('provider_meeting_mappings','meeting_lesson',false,array('lesson_id','projection_state')),
			array('provider_identity_mappings','teacher_identity',false,array('teacher_id','mapping_state')),
			array('integration_connections','teacher_connection',false,array('teacher_id','connection_state')),
		) as $index ) if ( ! self::has_index_columns( $p.$index[0], $index[1], $index[2], $index[3] ) ) throw new \RuntimeException('Migration verification failed: integration index '.$index[0].'.'.$index[1]);
		// This phase owns integration metadata only: it may never create academic or notification storage.
		foreach ( array('integration_lessons','integration_terms','integration_schedules','integration_deliveries','integration_attendance_cases','integration_notifications','integration_payments') as $forbidden ) {
			$physical = $p . $forbidden;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) === $physical ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-V must not own academic, attendance or delivery storage: '.$forbidden);
		}
	}

	/**
	 * Phase 2A.2-T payment-execution seam, provider mapping registry and Stripe adapter storage.
	 *
	 * Additive only: it creates the provider-account, mapping, secret, execution, dispatch, receipt,
	 * event and decision storage, performs no backfill, infers no provider account or mapping, settles
	 * nothing, creates no Term/Lesson/schedule row, adds no column to any existing table, and calls no
	 * provider. Every provider reference is stored as a keyed digest; the only place a raw provider
	 * reference can exist at all is the adapter-sealed dispatch descriptor, which is authenticated
	 * ciphertext this migration never reads.
	 *
	 * [C10-1] The per-event decision claim of §9.5 is deliberately **not** part of this migration: it is
	 * created and verified by the later migration `029_payment_event_decision_claim_authority`, so an
	 * installation that already completed 028 is repaired by a scheduled migration instead of failing
	 * this migration's verifier. Completion of 028 therefore means exactly the fifteen tables below.
	 */
	private static function install_payment_execution_seam():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}payment_provider_accounts (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,provider_key varchar(32) NOT NULL,mode varchar(8) NOT NULL,account_reference_digest char(64) NOT NULL,state varchar(16) NOT NULL,execution_state varchar(16) NOT NULL,credential_state varchar(16) NOT NULL,credential_key_version varchar(32) NULL,account_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY provider_account(provider_key,account_reference_digest,mode),KEY provider_state(provider_key,state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_account_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,payment_provider_account_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(48) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,from_execution_state varchar(16) NULL,to_execution_state varchar(16) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY account_sequence(payment_provider_account_id,event_sequence)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_account_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,payment_provider_account_id bigint unsigned NOT NULL,result_state varchar(16) NOT NULL,result_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY provider_account(payment_provider_account_id),KEY result_id(result_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_objects (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,payment_provider_account_id bigint unsigned NOT NULL,object_kind varchar(32) NOT NULL,canonical_kind varchar(32) NOT NULL,canonical_id bigint unsigned NOT NULL,object_reference_digest char(64) NOT NULL,state varchar(16) NOT NULL,active_slot tinyint unsigned NULL,link_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY provider_object(payment_provider_account_id,object_kind,object_reference_digest),UNIQUE KEY canonical_object(payment_provider_account_id,canonical_kind,canonical_id,object_kind,active_slot),KEY canonical(canonical_kind,canonical_id),KEY provider_account(payment_provider_account_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_object_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,payment_provider_object_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(48) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NOT NULL,evidence_reference_digest char(64) NOT NULL,evidence_at datetime NOT NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY object_sequence(payment_provider_object_id,event_sequence),KEY provider_object(payment_provider_object_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_object_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,payment_provider_object_id bigint unsigned NOT NULL,result_state varchar(16) NOT NULL,result_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY provider_object(payment_provider_object_id),KEY result_id(result_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_secrets (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,provider_key varchar(32) NOT NULL,payment_provider_account_id bigint unsigned NOT NULL,secret_class varchar(32) NOT NULL,mode varchar(8) NOT NULL,cipher_version varchar(16) NOT NULL,key_version varchar(32) NOT NULL,nonce varchar(64) NOT NULL,ciphertext text NOT NULL,state varchar(16) NOT NULL,active_slot tinyint unsigned NULL,secret_version int unsigned NOT NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,retired_at datetime NULL,retired_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY secret_slot(provider_key,secret_class,payment_provider_account_id,mode,active_slot),KEY provider_account(payment_provider_account_id),KEY secret_scope(provider_key,secret_class,state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_execution_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,student_id bigint unsigned NOT NULL,provider_account_id bigint unsigned NOT NULL,purchase_id bigint unsigned NULL,obligation_id bigint unsigned NOT NULL,collection_intent_id bigint unsigned NULL,renewal_cycle_id bigint unsigned NULL,provider_key varchar(32) NOT NULL,mode varchar(8) NOT NULL,amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,provider_reference_digest char(64) NULL,authorised_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest),KEY obligation(obligation_id),KEY intent(collection_intent_id),KEY cycle(renewal_cycle_id),KEY purchase(purchase_id),KEY provider_account(provider_account_id),KEY student(student_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_execution_attempts (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,execution_command_id bigint unsigned NOT NULL,attempt_sequence int unsigned NOT NULL,outcome_state varchar(24) NOT NULL,outcome_reason_code varchar(64) NULL,provider_reference_digest char(64) NULL,provider_occurred_at datetime NULL,attempted_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY attempt_sequence(execution_command_id,attempt_sequence),KEY command(execution_command_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_execution_results (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,execution_command_id bigint unsigned NOT NULL,result_state varchar(16) NOT NULL,result_id bigint unsigned NULL,reason_code varchar(64) NULL,resulted_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_result(execution_command_id),KEY result_state(result_state),KEY result_id(result_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_execution_dispatches (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,execution_command_id bigint unsigned NOT NULL,arbitration_subject_kind varchar(32) NOT NULL,arbitration_subject_id bigint unsigned NOT NULL,idempotency_key_digest char(64) NOT NULL,dispatch_state varchar(16) NOT NULL,claim_generation int unsigned NOT NULL,claim_token_digest char(64) NOT NULL,lease_expires_at datetime NULL,descriptor_cipher_version varchar(16) NOT NULL,descriptor_key_version varchar(32) NOT NULL,descriptor_nonce varchar(64) NOT NULL,descriptor_ciphertext text NOT NULL,descriptor_digest char(64) NOT NULL,claimed_at datetime NOT NULL,settled_at datetime NULL,active_claim_slot tinyint unsigned NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_dispatch(execution_command_id),UNIQUE KEY subject_claim(arbitration_subject_kind,arbitration_subject_id,active_claim_slot),KEY subject(arbitration_subject_kind,arbitration_subject_id),KEY dispatch_state(dispatch_state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_event_receipts (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,provider_key varchar(32) NOT NULL,payment_provider_account_id bigint unsigned NULL,account_selector_digest char(64) NULL,request_digest char(64) NOT NULL,signature_digest char(64) NULL,signature_key_version varchar(32) NULL,verification_state varchar(16) NOT NULL,refusal_reason_code varchar(64) NULL,source_digest char(64) NULL,body_bytes int unsigned NOT NULL,received_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY provider_received(provider_key,received_at),KEY request_digest(request_digest),KEY provider_account(payment_provider_account_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,receipt_id bigint unsigned NOT NULL,provider_key varchar(32) NOT NULL,payment_provider_account_id bigint unsigned NOT NULL,event_reference_digest char(64) NOT NULL,event_fact_digest char(64) NOT NULL,event_type varchar(48) NOT NULL,raw_type_digest char(64) NOT NULL,payload_digest char(64) NOT NULL,provider_occurred_at datetime NULL,received_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY provider_event(provider_key,event_reference_digest),KEY receipt(receipt_id),KEY received_at(received_at),KEY provider_account(payment_provider_account_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_event_decisions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,provider_event_id bigint unsigned NOT NULL,decision_sequence int unsigned NOT NULL,decision_state varchar(24) NOT NULL,reason_code varchar(64) NULL,evidence_kind varchar(16) NULL,offer_id bigint unsigned NULL,obligation_id bigint unsigned NULL,purchase_id bigint unsigned NULL,commercial_evidence_id bigint unsigned NULL,collection_intent_id bigint unsigned NULL,renewal_cycle_id bigint unsigned NULL,renewal_cycle_state varchar(24) NULL,collection_intent_state varchar(16) NULL,r2_consequence_state varchar(16) NULL,r2_reason_code varchar(64) NULL,execution_command_id bigint unsigned NULL,decided_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY decision_sequence(provider_event_id,decision_sequence),KEY event(provider_event_id),KEY offer(offer_id),KEY obligation(obligation_id),KEY purchase(purchase_id),KEY commercial_evidence(commercial_evidence_id),KEY intent(collection_intent_id),KEY cycle(renewal_cycle_id),KEY execution_command(execution_command_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}payment_provider_secret_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,provider_key varchar(32) NOT NULL,payment_provider_account_id bigint unsigned NULL,secret_class varchar(32) NOT NULL,mode varchar(8) NULL,audit_type varchar(24) NOT NULL,key_version varchar(32) NULL,command_key_digest char(64) NULL,reason_code varchar(64) NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY secret_timeline(provider_key,secret_class,occurred_at),KEY provider_account(payment_provider_account_id)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed: ' . $wpdb->last_error); }
	}

	/**
	 * Fail closed unless the Phase-T execution storage is exactly as designed.
	 *
	 * The verifier proves the fifteen-table set, the declared identity and reference contract, the
	 * append-only/mutable split, the digest nullability rule, the dispatch-claim arbitration shape, the
	 * sealed-envelope completeness rule and the non-null secret account scope. It rejects a raw
	 * reference column, a plaintext credential column, an academic/notification/settlement table
	 * smuggled into the phase, and a parent that does not itself declare the identity it is referenced
	 * by — for a Phase-T table and a frozen external authoritative table alike.
	 *
	 * [C10-1] It neither requires nor validates the per-event decision claim: that aggregate belongs to
	 * migration `029_payment_event_decision_claim_authority`, whose own verifier owns its shape. An
	 * installation that completed 028 before the claim aggregate existed therefore still satisfies this
	 * verifier, is repaired by the scheduled migration 029, and is then held to the claim verifier —
	 * never the other way round, which would fail closed on a database the migration ledger can repair.
	 */
	private static function verify_payment_execution_schema():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$spec = array(
			'payment_provider_accounts' => array('uid','reference_code','provider_key','mode','account_reference_digest','state','execution_state','credential_state','credential_key_version','account_version','created_at','updated_at','created_by','updated_by'),
			'payment_provider_account_events' => array('uid','payment_provider_account_id','event_sequence','event_type','from_state','to_state','from_execution_state','to_execution_state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by','created_at','created_by'),
			'payment_provider_account_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','payment_provider_account_id','result_state','result_id','created_at','created_by'),
			'payment_provider_objects' => array('uid','reference_code','payment_provider_account_id','object_kind','canonical_kind','canonical_id','object_reference_digest','state','active_slot','link_version','created_at','updated_at','created_by','updated_by'),
			'payment_provider_object_events' => array('uid','payment_provider_object_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by','created_at','created_by'),
			'payment_provider_object_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','payment_provider_object_id','result_state','result_id','created_at','created_by'),
			'payment_provider_secrets' => array('uid','provider_key','payment_provider_account_id','secret_class','mode','cipher_version','key_version','nonce','ciphertext','state','active_slot','secret_version','created_at','updated_at','created_by','updated_by','retired_at','retired_by'),
			'payment_execution_commands' => array('uid','command_domain','operation','command_key_digest','command_payload_digest','student_id','provider_account_id','purchase_id','obligation_id','collection_intent_id','renewal_cycle_id','provider_key','mode','amount_minor','currency','provider_reference_digest','authorised_at','created_at','created_by'),
			'payment_execution_attempts' => array('uid','execution_command_id','attempt_sequence','outcome_state','outcome_reason_code','provider_reference_digest','provider_occurred_at','attempted_at','recorded_at','recorded_by','created_at','created_by'),
			'payment_execution_results' => array('uid','execution_command_id','result_state','result_id','reason_code','resulted_at','recorded_at','recorded_by','created_at','created_by'),
			'payment_execution_dispatches' => array('uid','execution_command_id','arbitration_subject_kind','arbitration_subject_id','idempotency_key_digest','dispatch_state','claim_generation','claim_token_digest','lease_expires_at','descriptor_cipher_version','descriptor_key_version','descriptor_nonce','descriptor_ciphertext','descriptor_digest','claimed_at','settled_at','active_claim_slot','created_at','updated_at','created_by','updated_by'),
			'payment_provider_event_receipts' => array('uid','provider_key','payment_provider_account_id','account_selector_digest','request_digest','signature_digest','signature_key_version','verification_state','refusal_reason_code','source_digest','body_bytes','received_at','created_at','created_by'),
			'payment_provider_events' => array('uid','receipt_id','provider_key','payment_provider_account_id','event_reference_digest','event_fact_digest','event_type','raw_type_digest','payload_digest','provider_occurred_at','received_at','created_at','created_by'),
			'payment_provider_event_decisions' => array('uid','provider_event_id','decision_sequence','decision_state','reason_code','evidence_kind','offer_id','obligation_id','purchase_id','commercial_evidence_id','collection_intent_id','renewal_cycle_id','renewal_cycle_state','collection_intent_state','r2_consequence_state','r2_reason_code','execution_command_id','decided_at','recorded_at','recorded_by','created_at','created_by'),
			'payment_provider_secret_events' => array('uid','provider_key','payment_provider_account_id','secret_class','mode','audit_type','key_version','command_key_digest','reason_code','occurred_at','recorded_at','recorded_by','created_at','created_by'),
		);
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) );
			if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T storage must use InnoDB: '.$table);
			$identity = $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE 'id'" );
			if ( ! $identity || ! self::is_bigint_unsigned_type( (string) $identity->Type ) || strtoupper( (string) $identity->Extra ) !== 'AUTO_INCREMENT' || $identity->Key !== 'PRI' ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T identity contract: '.$table);
			if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE 'uid'" ) || ! self::has_index( $physical, 'uid', true ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T needs a unique public handle: '.$table);
			foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			foreach ( array('stripe','card','pan','cvc','iban','plaintext','secret_value','raw_body','provider_subscription','provider_intent') as $forbidden ) if ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '%{$forbidden}%'" ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T storage must stay provider-neutral and secret-free: '.$table.'.'.$forbidden);
			if ( $table !== 'payment_execution_dispatches' && $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '%descriptor%'" ) ) throw new \RuntimeException('Migration verification failed: only the dispatch claim may carry a sealed envelope: '.$table);
			foreach ( $wpdb->get_results( "SHOW COLUMNS FROM {$physical}" ) as $column ) {
				$name = strtolower( (string) $column->Field );
				if ( $name === 'id' || in_array( $name, $columns, true ) ) continue;
				if ( str_ends_with( $name, '_reference' ) || str_ends_with( $name, '_ref' ) ) throw new \RuntimeException('Migration verification failed: a raw reference column may not exist: '.$table.'.'.$name);
			}
		}
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $p . 'payment_%' ) ) as $table ) {
			$short = substr( (string) $table, strlen( $p ) );
			// [C10-1] The decision-claim aggregate is migration 029's own table: it may exist (the repair
			// has run) or not (028 completed before the aggregate) without either state failing the
			// fifteen-table proof of *this* migration.
			if ( $short === 'payment_provider_event_decision_claims' ) continue;
			if ( ! isset( $spec[ $short ] ) ) throw new \RuntimeException('Migration verification failed: table outside the declared Phase 2A.2-T set: '.$short);
		}
		foreach ( array('payment_provider_account_events','payment_provider_account_commands','payment_provider_object_events','payment_provider_object_commands','payment_execution_commands','payment_execution_attempts','payment_execution_results','payment_provider_event_receipts','payment_provider_events','payment_provider_event_decisions','payment_provider_secret_events') as $table ) {
			if ( $wpdb->get_row( "SHOW COLUMNS FROM {$p}{$table} LIKE 'updated_at'" ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T evidence must be append-only: '.$table);
		}
		$optionalDigests = array('payment_execution_commands.provider_reference_digest','payment_execution_attempts.provider_reference_digest','payment_provider_event_receipts.signature_digest','payment_provider_event_receipts.account_selector_digest','payment_provider_event_receipts.source_digest','payment_provider_secret_events.command_key_digest');
		foreach ( $spec as $table => $columns ) {
			foreach ( $wpdb->get_results( "SHOW COLUMNS FROM {$p}{$table}" ) as $column ) {
				if ( strtolower( (string) $column->Type ) !== 'char(64)' ) continue;
				$mayBeNull = in_array( $table.'.'.(string) $column->Field, $optionalDigests, true );
				if ( $mayBeNull ? $column->Null !== 'YES' : $column->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T digest nullability: '.$table.'.'.$column->Field);
			}
		}
		$externalParents = array('students','commercial_offers','commercial_purchases','commercial_offer_obligations','commercial_payment_evidence','collection_intents','renewal_cycles','recurring_enrolments');
		$references = array(
			'payment_provider_account_events.payment_provider_account_id'=>'payment_provider_accounts',
			'payment_provider_account_commands.payment_provider_account_id'=>'payment_provider_accounts',
			'payment_provider_account_commands.result_id'=>'payment_provider_account_events',
			'payment_provider_objects.payment_provider_account_id'=>'payment_provider_accounts',
			'payment_provider_object_events.payment_provider_object_id'=>'payment_provider_objects',
			'payment_provider_object_commands.payment_provider_object_id'=>'payment_provider_objects',
			'payment_provider_object_commands.result_id'=>'payment_provider_object_events',
			'payment_provider_secrets.payment_provider_account_id'=>'payment_provider_accounts',
			'payment_execution_commands.provider_account_id'=>'payment_provider_accounts',
			'payment_execution_commands.student_id'=>'students',
			'payment_execution_commands.purchase_id'=>'commercial_purchases',
			'payment_execution_commands.obligation_id'=>'commercial_offer_obligations',
			'payment_execution_commands.collection_intent_id'=>'collection_intents',
			'payment_execution_commands.renewal_cycle_id'=>'renewal_cycles',
			'payment_execution_attempts.execution_command_id'=>'payment_execution_commands',
			'payment_execution_results.execution_command_id'=>'payment_execution_commands',
			'payment_execution_results.result_id'=>'payment_execution_attempts',
			'payment_execution_dispatches.execution_command_id'=>'payment_execution_commands',
			'payment_provider_event_receipts.payment_provider_account_id'=>'payment_provider_accounts',
			'payment_provider_events.receipt_id'=>'payment_provider_event_receipts',
			'payment_provider_events.payment_provider_account_id'=>'payment_provider_accounts',
			'payment_provider_event_decisions.provider_event_id'=>'payment_provider_events',
			'payment_provider_event_decisions.offer_id'=>'commercial_offers',
			'payment_provider_event_decisions.obligation_id'=>'commercial_offer_obligations',
			'payment_provider_event_decisions.purchase_id'=>'commercial_purchases',
			'payment_provider_event_decisions.commercial_evidence_id'=>'commercial_payment_evidence',
			'payment_provider_event_decisions.collection_intent_id'=>'collection_intents',
			'payment_provider_event_decisions.renewal_cycle_id'=>'renewal_cycles',
			'payment_provider_event_decisions.execution_command_id'=>'payment_execution_commands',
			'payment_provider_secret_events.payment_provider_account_id'=>'payment_provider_accounts',
		);
		foreach ( $references as $reference => $parent ) {
			list( $table, $column ) = explode( '.', $reference );
			$columnRow = $wpdb->get_row( "SHOW COLUMNS FROM {$p}{$table} LIKE '{$column}'" );
			if ( ! $columnRow || ! self::is_bigint_unsigned_type( (string) $columnRow->Type ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T reference type '.$reference);
			if ( ! isset( $spec[ $parent ] ) && ! in_array( $parent, $externalParents, true ) ) throw new \RuntimeException('Migration verification failed: undeclared Phase 2A.2-T reference parent '.$reference);
			$parentPhysical = $p . $parent;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $parentPhysical ) ) !== $parentPhysical ) throw new \RuntimeException('Migration verification failed: missing reference parent '.$parent);
			$parentRow = $wpdb->get_row( "SHOW COLUMNS FROM {$parentPhysical} LIKE 'id'" );
			if ( ! $parentRow || ! self::is_bigint_unsigned_type( (string) $parentRow->Type ) || strtoupper( (string) $parentRow->Extra ) !== 'AUTO_INCREMENT' || $parentRow->Key !== 'PRI' ) throw new \RuntimeException('Migration verification failed: reference parent identity '.$parent);
			if ( ! self::indexLeadsWith( $p.$table, $column ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T reference index '.$reference);
		}
		foreach ( array(
			array('payment_provider_accounts','provider_account',true),array('payment_provider_objects','provider_object',true),
			array('payment_provider_objects','canonical_object',true),array('payment_provider_secrets','secret_slot',true),
			array('payment_execution_commands','command_key_digest',true),array('payment_execution_attempts','attempt_sequence',true),
			array('payment_execution_results','command_result',true),array('payment_execution_dispatches','command_dispatch',true),
			array('payment_execution_dispatches','subject_claim',true),array('payment_execution_dispatches','subject',false),
			array('payment_provider_events','provider_event',true),array('payment_provider_event_decisions','decision_sequence',true),
		) as $index ) if ( ! self::has_index( $p.$index[0], $index[1], $index[2] ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T index '.$index[1]);
		if ( ! self::has_index_columns( $p.'payment_provider_secrets', 'secret_slot', true, array('provider_key','secret_class','payment_provider_account_id','mode','active_slot') ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T secret scope index');
		$secretAccount = $wpdb->get_row( "SHOW COLUMNS FROM {$p}payment_provider_secrets LIKE 'payment_provider_account_id'" );
		if ( ! $secretAccount || $secretAccount->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: a provider secret may never be unscoped');
		foreach ( (array) $wpdb->get_col( "SELECT dispatch_state FROM {$p}payment_execution_dispatches" ) as $state ) if ( ! in_array( (string) $state, array('claimed','in_flight','settled','released'), true ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T dispatch state');
		$liveClaims = $wpdb->get_results( "SELECT arbitration_subject_kind,arbitration_subject_id,COUNT(*) AS total FROM {$p}payment_execution_dispatches WHERE active_claim_slot=1 GROUP BY arbitration_subject_kind,arbitration_subject_id HAVING total>1" );
		if ( $liveClaims ) throw new \RuntimeException('Migration verification failed: two live dispatch claims share one arbitration subject');
		foreach ( (array) $wpdb->get_results( "SELECT claim.dispatch_state AS dispatch_state,result.result_state AS paired_result,result.reason_code AS paired_reason FROM {$p}payment_execution_dispatches claim JOIN {$p}payment_execution_results result ON result.execution_command_id=claim.execution_command_id" ) as $claim ) {
			$permitted = (string) $claim->dispatch_state === 'released' && (string) $claim->paired_result === 'refused' && (string) $claim->paired_reason === 'dispatch_descriptor_unavailable';
			if ( ! $permitted ) throw new \RuntimeException('Migration verification failed: a claim may only coexist with its own descriptor refusal');
		}
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$p}payment_execution_dispatches" ) as $claim ) {
			foreach ( array('descriptor_cipher_version','descriptor_key_version','descriptor_nonce','descriptor_ciphertext','descriptor_digest') as $column ) if ( trim( (string) $claim->{$column} ) === '' ) throw new \RuntimeException('Migration verification failed: an incomplete sealed descriptor');
			if ( (int) $claim->claim_generation < 1 ) throw new \RuntimeException('Migration verification failed: a non-positive dispatch generation');
			$state = (string) $claim->dispatch_state;
			if ( $state === 'in_flight' && $claim->lease_expires_at === null ) throw new \RuntimeException('Migration verification failed: an in-flight dispatch claim must carry a lease');
			if ( ( $state === 'claimed' || $state === 'released' ) && $claim->lease_expires_at !== null ) throw new \RuntimeException('Migration verification failed: a released or claimed dispatch claim may not carry a lease');
		}
		foreach ( array('payment_terms','payment_lessons','payment_schedules','payment_notifications','payment_evidence','payment_settlements') as $forbidden ) {
			$physical = $p . $forbidden;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) === $physical ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T must not own academic, notification or settlement storage: '.$forbidden);
		}
	}

	/**
	 * Phase 2A.2-T per-event decision-claim authority (Schema 29, [C10-1]).
	 *
	 * The mutable claim row of §9.5 — the single owner of one provider event's owed decision — is this
	 * migration's own aggregate, and deliberately not a late addition to the already-completed migration
	 * 028. An installation that completed the fifteen-table migration 028 has no claim table, and 028 is
	 * never re-applied, so the claim table is created here: additively, from the current schema, with no
	 * backfill, no UPDATE/INSERT/ALTER, no inferred or taken-over claim and no settled obligation. A
	 * repaired installation therefore starts with an empty claim timeline, which is exactly the state a
	 * delivery that owes a decision expects, and the immediately following
	 * `verify_payment_event_decision_claim_schema()` proves the repair before the schema option advances.
	 */
	private static function install_payment_event_decision_claim_authority():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}payment_provider_event_decision_claims (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,provider_event_id bigint unsigned NOT NULL,claim_state varchar(16) NOT NULL,claim_generation int unsigned NOT NULL,claim_token_digest char(64) NOT NULL,lease_expires_at datetime NULL,claimed_at datetime NOT NULL,settled_at datetime NULL,active_claim_slot tinyint unsigned NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,created_by bigint unsigned NULL,updated_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE event_claim(provider_event_id,active_claim_slot),KEY provider_event(provider_event_id),KEY claim_state(claim_state)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed: ' . $wpdb->last_error); }
	}

	/**
	 * Fail closed unless the Phase-T per-event decision claim of §9.5 is exactly as designed.
	 *
	 * [C10-1] This verifier owns the claim aggregate: it runs after migration 029, on current-schema
	 * verification and unconditionally before the schema option may advance to 29. It is separate from
	 * `verify_payment_execution_schema()` because migration 028's verifier must stay satisfiable by an
	 * installation that completed 028 before the claim aggregate existed — the repair is *scheduled* by
	 * migration 029, so it must be provable after 029 and must never be assumed by 028.
	 *
	 * It rejects: a missing table or a non-InnoDB table; a table without the declared identity
	 * (`id`/`PRIMARY KEY`, `uid`/`UNIQUE uid`) or without the declared arbitration index
	 * (`UNIQUE event_claim(provider_event_id, active_claim_slot)` plus `KEY provider_event` and
	 * `KEY claim_state`); an undeclared, raw-reference, descriptor-bearing or secret-bearing column; a
	 * nullable fencing generation or a malformed token digest; a `provider_event_id` that is not a
	 * `bigint unsigned` parented at `payment_provider_events.id`; a row whose `claim_state` is not a
	 * `DECISION_CLAIM_STATES` member, whose generation is not positive, whose live (`claimed`) shape does
	 * not carry its live slot, its lease and no terminal instant, or whose terminal shape kept any of
	 * them; two live claims sharing one provider event; and a `settled` claim whose event carries no
	 * decision row at all.
	 */
	private static function verify_payment_event_decision_claim_schema():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$table = $p . 'payment_provider_event_decision_claims';
		$columns = array('uid','provider_event_id','claim_state','claim_generation','claim_token_digest','lease_expires_at','claimed_at','settled_at','active_claim_slot','created_at','updated_at','created_by','updated_by');
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) throw new \RuntimeException('Migration verification failed: missing payment_provider_event_decision_claims');
		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
		if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T decision-claim storage must use InnoDB');
		$identity = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'id'" );
		if ( ! $identity || ! self::is_bigint_unsigned_type( (string) $identity->Type ) || strtoupper( (string) $identity->Extra ) !== 'AUTO_INCREMENT' || $identity->Key !== 'PRI' ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T decision-claim identity contract');
		if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'uid'" ) || ! self::has_index( $table, 'uid', true ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T decision claims need a unique public handle');
		foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing payment_provider_event_decision_claims.'.$column);
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$table}" ) as $column ) {
			$name = strtolower( (string) $column->Field );
			if ( $name === 'id' || in_array( $name, $columns, true ) ) continue;
			throw new \RuntimeException('Migration verification failed: an undeclared Phase 2A.2-T decision-claim column: '.$name);
		}
		foreach ( array('stripe','card','pan','cvc','iban','plaintext','secret_value','raw_body','provider_subscription','provider_intent') as $forbidden ) if ( $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE '%{$forbidden}%'" ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T decision claims must stay provider-neutral and secret-free: '.$forbidden);
		if ( $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE '%descriptor%'" ) ) throw new \RuntimeException('Migration verification failed: only the dispatch claim may carry a sealed envelope: payment_provider_event_decision_claims');
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$table}" ) as $column ) {
			$name = strtolower( (string) $column->Field );
			if ( str_ends_with( $name, '_reference' ) || str_ends_with( $name, '_ref' ) ) throw new \RuntimeException('Migration verification failed: a raw reference column may not exist: payment_provider_event_decision_claims.'.$name);
		}
		$token = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'claim_token_digest'" );
		if ( ! $token || strtolower( (string) $token->Type ) !== 'char(64)' || $token->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: a decision-claim token digest must be a non-null char(64)');
		$generation = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'claim_generation'" );
		if ( ! $generation || $generation->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: a decision claim always declares its fencing generation');
		foreach ( array('lease_expires_at','settled_at','active_claim_slot') as $nullable ) {
			$row = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE '{$nullable}'" );
			if ( ! $row || $row->Null !== 'YES' ) throw new \RuntimeException('Migration verification failed: '.$nullable.' must be nullable on a decision claim');
		}
		foreach ( array('claimed_at','created_at','updated_at') as $instant ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE '{$instant}'" ) ) throw new \RuntimeException('Migration verification failed: the mutable decision claim must carry '.$instant);
		if ( ! self::has_index_columns( $table, 'event_claim', true, array('provider_event_id','active_claim_slot') ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T decision-claim arbitration index');
		if ( ! self::has_index( $table, 'provider_event', false ) || ! self::indexLeadsWith( $table, 'provider_event_id' ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T decision-claim provider-event index');
		if ( ! self::has_index( $table, 'claim_state', false ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T decision-claim state index');
		$reference = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'provider_event_id'" );
		if ( ! $reference || ! self::is_bigint_unsigned_type( (string) $reference->Type ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T reference type payment_provider_event_decision_claims.provider_event_id');
		$parent = $p . 'payment_provider_events';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $parent ) ) !== $parent ) throw new \RuntimeException('Migration verification failed: missing reference parent payment_provider_events');
		$parentRow = $wpdb->get_row( "SHOW COLUMNS FROM {$parent} LIKE 'id'" );
		if ( ! $parentRow || ! self::is_bigint_unsigned_type( (string) $parentRow->Type ) || strtoupper( (string) $parentRow->Extra ) !== 'AUTO_INCREMENT' || $parentRow->Key !== 'PRI' ) throw new \RuntimeException('Migration verification failed: reference parent identity payment_provider_events');
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$table}" ) as $decisionClaim ) {
			$state = (string) $decisionClaim->claim_state;
			if ( ! in_array( $state, array('claimed','settled','released'), true ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T decision-claim state');
			if ( (int) $decisionClaim->claim_generation < 1 ) throw new \RuntimeException('Migration verification failed: a non-positive decision-claim generation');
			if ( preg_match('/^[0-9a-f]{64}$/D', (string) $decisionClaim->claim_token_digest ) !== 1 ) throw new \RuntimeException('Migration verification failed: a malformed decision-claim token');
			if ( $state === 'claimed' && ( (string) $decisionClaim->active_claim_slot !== '1' || $decisionClaim->lease_expires_at === null || $decisionClaim->settled_at !== null ) ) throw new \RuntimeException('Migration verification failed: a live decision claim must carry its live slot, its lease and no terminal instant');
			if ( $state !== 'claimed' && ( $decisionClaim->active_claim_slot !== null || $decisionClaim->lease_expires_at !== null || $decisionClaim->settled_at === null ) ) throw new \RuntimeException('Migration verification failed: a terminal decision claim must release its slot and lease and record its terminal instant');
		}
		$liveDecisionClaims = $wpdb->get_results( "SELECT provider_event_id,COUNT(*) AS total FROM {$table} WHERE active_claim_slot=1 GROUP BY provider_event_id HAVING total>1" );
		if ( $liveDecisionClaims ) throw new \RuntimeException('Migration verification failed: two live decision claims share one provider event');
		$settledWithoutDecision = $wpdb->get_results( "SELECT claim.id FROM {$table} claim LEFT JOIN {$p}payment_provider_event_decisions decision ON decision.provider_event_id=claim.provider_event_id WHERE claim.claim_state='settled' AND decision.id IS NULL LIMIT 1" );
		if ( $settledWithoutDecision ) throw new \RuntimeException('Migration verification failed: a settled decision claim must carry the decision it appended');
		foreach ( array('payment_terms','payment_lessons','payment_schedules','payment_notifications','payment_evidence','payment_settlements') as $forbidden ) {
			$physical = $p . $forbidden;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) === $physical ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-T must not own academic, notification or settlement storage: '.$forbidden);
		}
	}

	private static function indexLeadsWith(string $table,string $column):bool{
		global $wpdb;
		foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM {$table}" ) as $row ) if ( (int) $row->Seq_in_index === 1 && (string) $row->Column_name === $column ) return true;
		return false;
	}

	/**
	 * Phase 2A.2-U finance, payability, effective-dated rate and statement authority (Schema 30).
	 *
	 * Additive only: it creates the twenty-one declared Finance tables, performs no `ALTER` on any
	 * existing table, backfills no domain fact and infers no rate, snapshot, evaluation, statement or
	 * correction. It writes exactly the three declared default policy versions and the single declared
	 * global policy serialisation root; `FINANCE_STATEMENT_TIMEZONE` is deliberately not seeded, because
	 * its unset state is the absence of a covering version rather than a null-valued row. Money is stored
	 * as an exact integer number of minor units with an explicit currency; no floating point is used.
	 */
	private static function install_finance_payability_rate_statement_authority():void{
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p = $wpdb->prefix . 'dzn_'; $c = $wpdb->get_charset_collate();
		$tables = array(
			"CREATE TABLE {$p}finance_policy_roots (id bigint unsigned NOT NULL AUTO_INCREMENT,root_key varchar(32) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY root_key(root_key)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_teacher_roots (id bigint unsigned NOT NULL AUTO_INCREMENT,teacher_id bigint unsigned NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NULL,PRIMARY KEY(id),UNIQUE KEY teacher(teacher_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_policies (id bigint unsigned NOT NULL AUTO_INCREMENT,policy_key varchar(64) NOT NULL,policy_version int unsigned NOT NULL,policy_value varchar(191) NOT NULL,value_type varchar(24) NOT NULL,effective_from datetime NOT NULL,status varchar(16) NOT NULL,reason_code varchar(64) NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY policy_version(policy_key,policy_version),UNIQUE KEY policy_effective(policy_key,effective_from),KEY policy_status(policy_key,status)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_policy_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,policy_key varchar(64) NOT NULL,policy_version int unsigned NULL,policy_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_policy_id bigint unsigned NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY command_key_digest(command_key_digest),KEY policy_key_operation(policy_key,operation),KEY policy_operation(policy_id,operation),KEY result_policy_operation(result_policy_id,operation)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_teacher_rates (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,teacher_id bigint unsigned NOT NULL,scope_kind varchar(16) NOT NULL,course_scope_id bigint unsigned NOT NULL,compensation_basis varchar(24) NOT NULL,amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,effective_from datetime NOT NULL,effective_until datetime NULL,status varchar(16) NOT NULL,reason_code varchar(64) NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,rate_version int unsigned NOT NULL,active_slot tinyint unsigned NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY scope_version(teacher_id,scope_kind,course_scope_id,rate_version),UNIQUE KEY teacher_scope_slot(teacher_id,scope_kind,course_scope_id,active_slot),KEY teacher_status(teacher_id,status),KEY course_scope(course_scope_id),KEY effective(effective_from,effective_until)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_teacher_rate_events (id bigint unsigned NOT NULL AUTO_INCREMENT,rate_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(24) NOT NULL,from_status varchar(16) NULL,to_status varchar(16) NOT NULL,effective_until datetime NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY rate_sequence(rate_id,event_sequence),KEY rate_event_type(event_type)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_teacher_rate_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,teacher_id bigint unsigned NOT NULL,rate_id bigint unsigned NULL,scope_kind varchar(16) NULL,course_scope_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_rate_id bigint unsigned NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY command_key_digest(command_key_digest),KEY teacher_operation(teacher_id,operation),KEY rate_operation(rate_id,operation),KEY course_scope_operation(course_scope_id,operation),KEY result_rate_operation(result_rate_id,operation)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_lesson_snapshots (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,lesson_id bigint unsigned NOT NULL,enrolment_id bigint unsigned NULL,term_id bigint unsigned NULL,teacher_id bigint unsigned NOT NULL,teacher_assignment_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,lesson_kind varchar(16) NOT NULL,schedule_version_id bigint unsigned NOT NULL,occurrence_starts_at_utc datetime NOT NULL,occurrence_ends_at_utc datetime NOT NULL,duration_minutes smallint unsigned NOT NULL,snapshot_instant_utc datetime NOT NULL,snapshot_boundary varchar(24) NOT NULL,rate_id bigint unsigned NOT NULL,rate_version int unsigned NOT NULL,scope_kind varchar(16) NOT NULL,compensation_basis varchar(24) NOT NULL,rate_amount_minor bigint unsigned NOT NULL,rate_effective_from datetime NOT NULL,currency char(3) NOT NULL,derived_amount_minor bigint unsigned NOT NULL,intro_policy_key varchar(64) NULL,intro_policy_version int unsigned NULL,payability_disposition_at_capture varchar(16) NOT NULL,derivation_digest char(64) NOT NULL,rule_version varchar(48) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY lesson_id(lesson_id),KEY teacher_instant(teacher_id,snapshot_instant_utc),KEY enrolment(enrolment_id),KEY term(term_id),KEY teacher_assignment(teacher_assignment_id),KEY course(course_id),KEY rate(rate_id),KEY schedule_version(schedule_version_id),KEY intro_policy(intro_policy_key,intro_policy_version)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_snapshot_corrections (id bigint unsigned NOT NULL AUTO_INCREMENT,snapshot_id bigint unsigned NOT NULL,lesson_id bigint unsigned NOT NULL,correction_sequence int unsigned NOT NULL,applicable_slot tinyint unsigned NULL,corrected_rate_id bigint unsigned NOT NULL,corrected_rate_version int unsigned NOT NULL,corrected_rate_amount_minor bigint unsigned NOT NULL,corrected_currency char(3) NOT NULL,corrected_derived_amount_minor bigint unsigned NOT NULL,intro_policy_key varchar(64) NULL,intro_policy_version int unsigned NULL,prior_snapshot_digest char(64) NOT NULL,derivation_digest char(64) NOT NULL,reason_code varchar(64) NOT NULL,note text NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,superseded_at datetime NULL,superseded_by_correction_id bigint unsigned NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY snapshot_sequence(snapshot_id,correction_sequence),UNIQUE KEY snapshot_applicable(snapshot_id,applicable_slot),KEY lesson(lesson_id),KEY corrected_rate(corrected_rate_id),KEY superseded_by(superseded_by_correction_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_snapshot_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,teacher_id bigint unsigned NOT NULL,lesson_id bigint unsigned NOT NULL,snapshot_id bigint unsigned NULL,correction_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_snapshot_id bigint unsigned NULL,result_correction_id bigint unsigned NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY command_key_digest(command_key_digest),KEY teacher_operation(teacher_id,operation),KEY lesson_operation(lesson_id,operation),KEY snapshot_operation(snapshot_id,operation),KEY correction_operation(correction_id,operation),KEY result_snapshot_operation(result_snapshot_id,operation),KEY result_correction_operation(result_correction_id,operation)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_payability_evaluations (id bigint unsigned NOT NULL AUTO_INCREMENT,lesson_id bigint unsigned NOT NULL,evaluation_sequence int unsigned NOT NULL,applicable_slot tinyint unsigned NULL,disposition varchar(16) NOT NULL,basis_code varchar(48) NOT NULL,lesson_kind varchar(16) NOT NULL,delivery_outcome_id bigint unsigned NULL,delivery_state varchar(24) NULL,attendance_state varchar(24) NULL,remedy_class varchar(24) NULL,academy_obligation_id bigint unsigned NULL,schedule_version_id bigint unsigned NULL,snapshot_id bigint unsigned NOT NULL,override_id bigint unsigned NULL,policy_key varchar(64) NULL,policy_version int unsigned NULL,derivation_digest char(64) NOT NULL,rule_version varchar(48) NOT NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,superseded_at datetime NULL,superseded_by_evaluation_id bigint unsigned NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY lesson_sequence(lesson_id,evaluation_sequence),UNIQUE KEY lesson_applicable(lesson_id,applicable_slot),KEY lesson_disposition(lesson_id,disposition),KEY snapshot(snapshot_id),KEY delivery_outcome(delivery_outcome_id),KEY academy_obligation(academy_obligation_id),KEY schedule_version(schedule_version_id),KEY override(override_id),KEY superseded_by(superseded_by_evaluation_id),KEY evaluation_policy(policy_key,policy_version)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_payability_overrides (id bigint unsigned NOT NULL AUTO_INCREMENT,lesson_id bigint unsigned NOT NULL,override_sequence int unsigned NOT NULL,prior_evaluation_id bigint unsigned NOT NULL,prior_derivation_digest char(64) NOT NULL,disposition varchar(16) NOT NULL,reason_code varchar(64) NOT NULL,note text NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,result_evaluation_id bigint unsigned NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY lesson_sequence(lesson_id,override_sequence),KEY prior_evaluation(prior_evaluation_id),KEY result_evaluation(result_evaluation_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_payability_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,teacher_id bigint unsigned NOT NULL,lesson_id bigint unsigned NOT NULL,evaluation_id bigint unsigned NULL,override_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_evaluation_id bigint unsigned NULL,result_override_id bigint unsigned NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY command_key_digest(command_key_digest),KEY teacher_operation(teacher_id,operation),KEY lesson_operation(lesson_id,operation),KEY evaluation_operation(evaluation_id,operation),KEY override_operation(override_id,operation),KEY result_evaluation_operation(result_evaluation_id,operation),KEY result_override_operation(result_override_id,operation)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_statements (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,teacher_id bigint unsigned NOT NULL,period_start_utc datetime NOT NULL,period_end_utc datetime NOT NULL,period_timezone varchar(64) NULL,period_label varchar(64) NULL,currency char(3) NOT NULL,state varchar(16) NOT NULL,statement_version int unsigned NOT NULL,superseded_statement_id bigint unsigned NULL,superseded_at datetime NULL,superseded_by_statement_id bigint unsigned NULL,timezone_policy_version int unsigned NULL,rule_version varchar(48) NOT NULL,derivation_digest char(64) NOT NULL,total_line_count int unsigned NOT NULL,payable_line_count int unsigned NOT NULL,payable_amount_minor bigint unsigned NOT NULL,non_payable_line_count int unsigned NOT NULL,pending_line_count int unsigned NOT NULL,excluded_archived_count int unsigned NOT NULL,issued_at datetime NULL,issued_by bigint unsigned NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY teacher_period_version(teacher_id,period_start_utc,period_end_utc,statement_version),KEY teacher_state(teacher_id,state),KEY period(period_start_utc,period_end_utc),KEY superseded_statement(superseded_statement_id),KEY superseded_by(superseded_by_statement_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_statement_lines (id bigint unsigned NOT NULL AUTO_INCREMENT,statement_id bigint unsigned NOT NULL,line_sequence int unsigned NOT NULL,lesson_id bigint unsigned NOT NULL,snapshot_id bigint unsigned NOT NULL,snapshot_correction_id bigint unsigned NULL,payability_evaluation_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,course_id bigint unsigned NOT NULL,lesson_kind varchar(16) NOT NULL,occurrence_starts_at_utc datetime NOT NULL,occurrence_ends_at_utc datetime NOT NULL,duration_minutes smallint unsigned NOT NULL,delivery_state varchar(24) NULL,attendance_state varchar(24) NULL,remedy_class varchar(24) NULL,disposition varchar(16) NOT NULL,basis_code varchar(48) NOT NULL,rate_id bigint unsigned NOT NULL,rate_version int unsigned NOT NULL,compensation_basis varchar(24) NOT NULL,rate_amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,line_amount_minor bigint unsigned NOT NULL,derivation_digest char(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY statement_sequence(statement_id,line_sequence),UNIQUE KEY statement_lesson(statement_id,lesson_id),KEY snapshot(snapshot_id),KEY lesson(lesson_id),KEY statement_disposition(statement_id,disposition),KEY snapshot_correction(snapshot_correction_id),KEY evaluation(payability_evaluation_id),KEY teacher(teacher_id),KEY course(course_id),KEY rate(rate_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_statement_events (id bigint unsigned NOT NULL AUTO_INCREMENT,statement_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(24) NOT NULL,from_state varchar(16) NULL,to_state varchar(16) NOT NULL,superseded_by_statement_id bigint unsigned NULL,reason_code varchar(64) NOT NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY statement_sequence(statement_id,event_sequence),KEY superseded_by(superseded_by_statement_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_statement_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,teacher_id bigint unsigned NOT NULL,statement_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_statement_id bigint unsigned NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY command_key_digest(command_key_digest),KEY teacher_operation(teacher_id,operation),KEY statement_operation(statement_id,operation),KEY result_statement_operation(result_statement_id,operation)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_reconciliation_runs (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,period_start_utc datetime NOT NULL,period_end_utc datetime NOT NULL,teacher_id bigint unsigned NULL,rule_version varchar(48) NOT NULL,state varchar(16) NOT NULL,failure_reason_code varchar(64) NULL,line_count int unsigned NOT NULL,matched_count int unsigned NOT NULL,mismatch_count int unsigned NOT NULL,unresolved_count int unsigned NOT NULL,findings_digest char(64) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY teacher_period(teacher_id,period_start_utc,period_end_utc),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_reconciliation_findings (id bigint unsigned NOT NULL AUTO_INCREMENT,run_id bigint unsigned NOT NULL,finding_sequence int unsigned NOT NULL,finding_code varchar(64) NOT NULL,severity varchar(16) NOT NULL,teacher_id bigint unsigned NULL,lesson_id bigint unsigned NULL,snapshot_id bigint unsigned NULL,evaluation_id bigint unsigned NULL,statement_id bigint unsigned NULL,line_id bigint unsigned NULL,rate_id bigint unsigned NULL,expected_digest char(64) NULL,observed_digest char(64) NULL,expected_amount_minor bigint unsigned NULL,observed_amount_minor bigint unsigned NULL,detected_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY run_sequence(run_id,finding_sequence),KEY finding_code(finding_code,severity),KEY teacher(teacher_id),KEY lesson(lesson_id),KEY snapshot(snapshot_id),KEY evaluation(evaluation_id),KEY statement(statement_id),KEY line(line_id),KEY rate(rate_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_reconciliation_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,command_domain varchar(48) NOT NULL,operation varchar(48) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,teacher_id bigint unsigned NULL,run_id bigint unsigned NULL,exception_id bigint unsigned NULL,result_state varchar(32) NOT NULL,result_run_id bigint unsigned NULL,result_exception_id bigint unsigned NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY command_key_digest(command_key_digest),KEY teacher_operation(teacher_id,operation),KEY run_operation(run_id,operation),KEY exception_operation(exception_id,operation),KEY result_run_operation(result_run_id,operation),KEY result_exception_operation(result_exception_id,operation)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_exceptions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,reason_code varchar(64) NOT NULL,severity varchar(16) NOT NULL,state varchar(16) NOT NULL,fingerprint char(64) NOT NULL,summary varchar(255) NOT NULL,safe_detail text NULL,teacher_id bigint unsigned NULL,lesson_id bigint unsigned NULL,statement_id bigint unsigned NULL,snapshot_id bigint unsigned NULL,detected_at datetime NOT NULL,last_seen_at datetime NOT NULL,occurrence_count int unsigned NOT NULL,resolved_at datetime NULL,resolved_by bigint unsigned NULL,resolution_note text NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),KEY fingerprint_state(fingerprint,state),KEY reason_state(reason_code,state),KEY detected_at(detected_at),KEY teacher(teacher_id),KEY lesson(lesson_id),KEY statement(statement_id),KEY snapshot(snapshot_id)) ENGINE=InnoDB $c",
		);
		foreach ( $tables as $sql ) { dbDelta( self::dbdelta_sql( $sql ) ); if ( $wpdb->last_error !== '' ) throw new \RuntimeException('Migration operation failed: ' . $wpdb->last_error); }
		$now = gmdate( 'Y-m-d H:i:s' );
		// §13.5: the one declared structural row. Insert-or-resolve on `UNIQUE root_key`, so a repeat
		// migration converges on the existing root instead of failing or duplicating it.
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}finance_policy_roots WHERE root_key='finance_policy'" ) === 0 ) {
			$old = $wpdb->suppress_errors( true );
			$wpdb->insert( $p . 'finance_policy_roots', array( 'root_key' => 'finance_policy', 'created_at' => $now, 'created_by' => null ) );
			$rootError = $wpdb->last_error;
			$wpdb->suppress_errors( $old );
			if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}finance_policy_roots WHERE root_key='finance_policy'" ) !== 1 ) throw new \RuntimeException('Migration operation failed: finance policy root: ' . $rootError);
		}
		// §13.5: the one declared seed — version 1 of the three payability/compensation keys, each active
		// from the migration instant. This is configuration this contract declares, not an inference from
		// data. `FINANCE_STATEMENT_TIMEZONE` is deliberately absent: unset is the absence of a version.
		foreach ( array( 'INTRO_PAYABILITY_POLICY' => 'non_payable', 'STUDENT_NO_SHOW_COMPENSATION_POLICY' => 'payable', 'INTERRUPTION_COMPENSATION_POLICY' => 'payable' ) as $key => $value ) {
			if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}finance_policies WHERE policy_key=%s AND policy_version=1", $key ) ) === 0 ) {
				$wpdb->insert( $p . 'finance_policies', array(
					'policy_key' => $key, 'policy_version' => 1, 'policy_value' => $value, 'value_type' => 'policy_reference',
					'effective_from' => $now, 'status' => 'active', 'reason_code' => 'phase_u_declared_default',
					'evidence_channel' => 'platform_default', 'evidence_reference_digest' => hash( 'sha256', 'phase_u_declared_default:' . $key ), 'evidence_at' => $now,
					'recorded_at' => $now, 'recorded_by' => 0, 'created_at' => $now, 'created_by' => 0, 'updated_at' => $now,
				) );
				if ( $wpdb->last_error !== '' ) throw new \RuntimeException( 'Migration operation failed: finance policy seed: ' . $wpdb->last_error );
			}
		}
	}

	/**
	 * Fail closed unless Phase-U Finance storage is exactly as designed (contract §13.4).
	 *
	 * It runs after migration 030, on current-schema verification and unconditionally before the schema
	 * option may advance to 30 — the same three call sites every other phase verifier uses. It rejects a
	 * missing or undeclared table, a table without the declared identity, a `uid`/`reference_code` outside
	 * the five declared handle tables, a mutable column beyond the declared set, a missing declared index,
	 * a `*_id` that is not the leftmost column of a named index, a parent outside §13.3 (including the
	 * legacy `lesson_schedule_versions` table), a malformed digest column, a forbidden column name, a
	 * smuggled table, a statement/correction/line/rate/policy shape the contract forbids, a reason code
	 * outside its declared set, a missing/duplicated policy root, and — §13.4 rule 14 — a policy version
	 * that has stolen the coverage of an already-recorded dependent Finance fact.
	 */
	private static function verify_finance_payability_rate_statement_schema():void{
		global $wpdb; $p = $wpdb->prefix . 'dzn_';
		$spec = array(
			'finance_policy_roots' => array('root_key','created_at','created_by'),
			'finance_teacher_roots' => array('teacher_id','created_at','created_by'),
			'finance_policies' => array('policy_key','policy_version','policy_value','value_type','effective_from','status','reason_code','evidence_channel','evidence_reference_digest','evidence_at','recorded_at','recorded_by','created_at','created_by','updated_at'),
			'finance_policy_commands' => array('command_domain','operation','command_key_digest','command_payload_digest','policy_key','policy_version','policy_id','result_state','result_policy_id','reason_code','created_at','created_by'),
			'finance_teacher_rates' => array('uid','reference_code','teacher_id','scope_kind','course_scope_id','compensation_basis','amount_minor','currency','effective_from','effective_until','status','reason_code','evidence_channel','evidence_reference_digest','evidence_at','rate_version','active_slot','recorded_at','recorded_by','created_at','created_by','updated_at'),
			'finance_teacher_rate_events' => array('rate_id','event_sequence','event_type','from_status','to_status','effective_until','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by','created_at','created_by'),
			'finance_teacher_rate_commands' => array('command_domain','operation','command_key_digest','command_payload_digest','teacher_id','rate_id','scope_kind','course_scope_id','result_state','result_rate_id','reason_code','created_at','created_by'),
			'finance_lesson_snapshots' => array('uid','reference_code','lesson_id','enrolment_id','term_id','teacher_id','teacher_assignment_id','course_id','lesson_kind','schedule_version_id','occurrence_starts_at_utc','occurrence_ends_at_utc','duration_minutes','snapshot_instant_utc','snapshot_boundary','rate_id','rate_version','scope_kind','compensation_basis','rate_amount_minor','rate_effective_from','currency','derived_amount_minor','intro_policy_key','intro_policy_version','payability_disposition_at_capture','derivation_digest','rule_version','created_at','created_by'),
			'finance_snapshot_corrections' => array('snapshot_id','lesson_id','correction_sequence','applicable_slot','corrected_rate_id','corrected_rate_version','corrected_rate_amount_minor','corrected_currency','corrected_derived_amount_minor','intro_policy_key','intro_policy_version','prior_snapshot_digest','derivation_digest','reason_code','note','evidence_channel','evidence_reference_digest','evidence_at','superseded_at','superseded_by_correction_id','recorded_at','recorded_by','created_at','created_by'),
			'finance_snapshot_commands' => array('command_domain','operation','command_key_digest','command_payload_digest','teacher_id','lesson_id','snapshot_id','correction_id','result_state','result_snapshot_id','result_correction_id','reason_code','created_at','created_by'),
			'finance_payability_evaluations' => array('lesson_id','evaluation_sequence','applicable_slot','disposition','basis_code','lesson_kind','delivery_outcome_id','delivery_state','attendance_state','remedy_class','academy_obligation_id','schedule_version_id','snapshot_id','override_id','policy_key','policy_version','derivation_digest','rule_version','reason_code','evidence_channel','evidence_reference_digest','evidence_at','superseded_at','superseded_by_evaluation_id','recorded_at','recorded_by','created_at','created_by'),
			'finance_payability_overrides' => array('lesson_id','override_sequence','prior_evaluation_id','prior_derivation_digest','disposition','reason_code','note','evidence_channel','evidence_reference_digest','evidence_at','result_evaluation_id','recorded_at','recorded_by','created_at','created_by'),
			'finance_payability_commands' => array('command_domain','operation','command_key_digest','command_payload_digest','teacher_id','lesson_id','evaluation_id','override_id','result_state','result_evaluation_id','result_override_id','reason_code','created_at','created_by'),
			'finance_statements' => array('uid','reference_code','teacher_id','period_start_utc','period_end_utc','period_timezone','period_label','currency','state','statement_version','superseded_statement_id','superseded_at','superseded_by_statement_id','timezone_policy_version','rule_version','derivation_digest','total_line_count','payable_line_count','payable_amount_minor','non_payable_line_count','pending_line_count','excluded_archived_count','issued_at','issued_by','created_at','created_by','updated_at','updated_by'),
			'finance_statement_lines' => array('statement_id','line_sequence','lesson_id','snapshot_id','snapshot_correction_id','payability_evaluation_id','teacher_id','course_id','lesson_kind','occurrence_starts_at_utc','occurrence_ends_at_utc','duration_minutes','delivery_state','attendance_state','remedy_class','disposition','basis_code','rate_id','rate_version','compensation_basis','rate_amount_minor','currency','line_amount_minor','derivation_digest','created_at','created_by'),
			'finance_statement_events' => array('statement_id','event_sequence','event_type','from_state','to_state','superseded_by_statement_id','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by','created_at','created_by'),
			'finance_statement_commands' => array('command_domain','operation','command_key_digest','command_payload_digest','teacher_id','statement_id','result_state','result_statement_id','reason_code','created_at','created_by'),
			'finance_reconciliation_runs' => array('uid','reference_code','period_start_utc','period_end_utc','teacher_id','rule_version','state','failure_reason_code','line_count','matched_count','mismatch_count','unresolved_count','findings_digest','created_at','created_by'),
			'finance_reconciliation_findings' => array('run_id','finding_sequence','finding_code','severity','teacher_id','lesson_id','snapshot_id','evaluation_id','statement_id','line_id','rate_id','expected_digest','observed_digest','expected_amount_minor','observed_amount_minor','detected_at','created_at','created_by'),
			'finance_reconciliation_commands' => array('command_domain','operation','command_key_digest','command_payload_digest','teacher_id','run_id','exception_id','result_state','result_run_id','result_exception_id','reason_code','created_at','created_by'),
			'finance_exceptions' => array('uid','reference_code','reason_code','severity','state','fingerprint','summary','safe_detail','teacher_id','lesson_id','statement_id','snapshot_id','detected_at','last_seen_at','occurrence_count','resolved_at','resolved_by','resolution_note','created_at','created_by','updated_at','updated_by'),
		);
		$originDone=in_array('051_teacher_rate_origin',(array)get_option(self::COMPLETED,array()),true);
		if($originDone||$wpdb->get_row("SHOW COLUMNS FROM {$p}finance_teacher_rates LIKE 'rate_origin'"))$spec['finance_teacher_rates'][]='rate_origin';
		if($originDone||$wpdb->get_row("SHOW COLUMNS FROM {$p}finance_teacher_rates LIKE 'origin_setting_version'"))$spec['finance_teacher_rates'][]='origin_setting_version';
		$exceptionsDeduped=in_array('087_finance_exception_dedupe',(array)get_option(self::COMPLETED,array()),true)||(bool)$wpdb->get_row("SHOW COLUMNS FROM {$p}finance_exceptions LIKE 'open_fingerprint'");
		if($exceptionsDeduped)$spec['finance_exceptions'][]='open_fingerprint';
		$handleTables = array('finance_teacher_rates','finance_lesson_snapshots','finance_statements','finance_reconciliation_runs','finance_exceptions');
		$appendOnly = array('finance_policy_commands','finance_teacher_rate_events','finance_teacher_rate_commands','finance_lesson_snapshots','finance_snapshot_corrections','finance_snapshot_commands','finance_payability_evaluations','finance_payability_overrides','finance_payability_commands','finance_statement_lines','finance_statement_events','finance_statement_commands','finance_reconciliation_runs','finance_reconciliation_findings','finance_reconciliation_commands');
		$mutable = array(
			'finance_policy_roots' => array(),
			'finance_teacher_roots' => array(),
			'finance_policy_commands' => array(),
			'finance_teacher_rate_events' => array(),
			'finance_teacher_rate_commands' => array(),
			'finance_lesson_snapshots' => array(),
			'finance_snapshot_commands' => array(),
			'finance_payability_commands' => array(),
			'finance_statement_lines' => array(),
			'finance_statement_events' => array(),
			'finance_statement_commands' => array(),
			'finance_reconciliation_runs' => array(),
			'finance_reconciliation_findings' => array(),
			'finance_reconciliation_commands' => array(),
			'finance_policies' => array('status','updated_at'),
			'finance_teacher_rates' => array('effective_until','status','active_slot','updated_at'),
			'finance_snapshot_corrections' => array('superseded_at','superseded_by_correction_id','applicable_slot'),
			'finance_payability_evaluations' => array('superseded_at','superseded_by_evaluation_id','applicable_slot'),
			'finance_payability_overrides' => array('result_evaluation_id'),
			'finance_statements' => array('state','superseded_at','superseded_by_statement_id','issued_at','issued_by','updated_at','updated_by','derivation_digest','total_line_count','payable_line_count','payable_amount_minor','non_payable_line_count','pending_line_count','excluded_archived_count'),
			'finance_exceptions' => array('state','last_seen_at','occurrence_count','resolved_at','resolved_by','resolution_note','updated_at','updated_by','reference_code'),
		);
		$statementLifecycleAuthority=in_array('106_statement_lifecycle_authority',(array)get_option(self::COMPLETED,array()),true)||(bool)$wpdb->get_row("SHOW COLUMNS FROM {$p}finance_statement_events LIKE 'event_uid'");
		$digestOptional = array('finance_policies.evidence_reference_digest','finance_teacher_rates.evidence_reference_digest','finance_teacher_rate_events.evidence_reference_digest','finance_snapshot_corrections.evidence_reference_digest','finance_payability_evaluations.evidence_reference_digest','finance_payability_overrides.evidence_reference_digest','finance_statement_events.evidence_reference_digest','finance_reconciliation_findings.expected_digest','finance_reconciliation_findings.observed_digest');
		if($exceptionsDeduped)$digestOptional[]='finance_exceptions.open_fingerprint';
		if($statementLifecycleAuthority)$digestOptional[]='finance_statement_events.command_key_digest';
		$externalParents = array('teachers','courses','enrolments','terms','lessons','canonical_lesson_schedule_versions','teacher_assignments','canonical_lesson_delivery_outcomes','canonical_academy_obligations','commercial_offers','commercial_offer_obligations','commercial_purchases','commercial_payment_evidence','renewal_cycles','collection_intents','refund_review_cases','payment_execution_results');
		$references = array(
			'finance_teacher_roots.teacher_id'=>'teachers',
			'finance_policy_commands.policy_id'=>'finance_policies','finance_policy_commands.result_policy_id'=>'finance_policies',
			'finance_teacher_rates.teacher_id'=>'teachers','finance_teacher_rates.course_scope_id'=>'courses',
			'finance_teacher_rate_events.rate_id'=>'finance_teacher_rates',
			'finance_teacher_rate_commands.teacher_id'=>'teachers','finance_teacher_rate_commands.rate_id'=>'finance_teacher_rates','finance_teacher_rate_commands.result_rate_id'=>'finance_teacher_rates',
			'finance_lesson_snapshots.lesson_id'=>'lessons','finance_lesson_snapshots.enrolment_id'=>'enrolments','finance_lesson_snapshots.term_id'=>'terms','finance_lesson_snapshots.teacher_id'=>'teachers','finance_lesson_snapshots.teacher_assignment_id'=>'teacher_assignments','finance_lesson_snapshots.course_id'=>'courses','finance_lesson_snapshots.schedule_version_id'=>'canonical_lesson_schedule_versions','finance_lesson_snapshots.rate_id'=>'finance_teacher_rates',
			'finance_snapshot_corrections.snapshot_id'=>'finance_lesson_snapshots','finance_snapshot_corrections.lesson_id'=>'lessons','finance_snapshot_corrections.corrected_rate_id'=>'finance_teacher_rates','finance_snapshot_corrections.superseded_by_correction_id'=>'finance_snapshot_corrections',
			'finance_snapshot_commands.teacher_id'=>'teachers','finance_snapshot_commands.lesson_id'=>'lessons','finance_snapshot_commands.snapshot_id'=>'finance_lesson_snapshots','finance_snapshot_commands.correction_id'=>'finance_snapshot_corrections','finance_snapshot_commands.result_snapshot_id'=>'finance_lesson_snapshots','finance_snapshot_commands.result_correction_id'=>'finance_snapshot_corrections',
			'finance_payability_evaluations.lesson_id'=>'lessons','finance_payability_evaluations.delivery_outcome_id'=>'canonical_lesson_delivery_outcomes','finance_payability_evaluations.academy_obligation_id'=>'canonical_academy_obligations','finance_payability_evaluations.schedule_version_id'=>'canonical_lesson_schedule_versions','finance_payability_evaluations.snapshot_id'=>'finance_lesson_snapshots','finance_payability_evaluations.override_id'=>'finance_payability_overrides','finance_payability_evaluations.superseded_by_evaluation_id'=>'finance_payability_evaluations',
			'finance_payability_overrides.lesson_id'=>'lessons','finance_payability_overrides.prior_evaluation_id'=>'finance_payability_evaluations','finance_payability_overrides.result_evaluation_id'=>'finance_payability_evaluations',
			'finance_payability_commands.teacher_id'=>'teachers','finance_payability_commands.lesson_id'=>'lessons','finance_payability_commands.evaluation_id'=>'finance_payability_evaluations','finance_payability_commands.override_id'=>'finance_payability_overrides','finance_payability_commands.result_evaluation_id'=>'finance_payability_evaluations','finance_payability_commands.result_override_id'=>'finance_payability_overrides',
			'finance_statements.teacher_id'=>'teachers','finance_statements.superseded_statement_id'=>'finance_statements','finance_statements.superseded_by_statement_id'=>'finance_statements',
			'finance_statement_lines.statement_id'=>'finance_statements','finance_statement_lines.lesson_id'=>'lessons','finance_statement_lines.snapshot_id'=>'finance_lesson_snapshots','finance_statement_lines.snapshot_correction_id'=>'finance_snapshot_corrections','finance_statement_lines.payability_evaluation_id'=>'finance_payability_evaluations','finance_statement_lines.teacher_id'=>'teachers','finance_statement_lines.course_id'=>'courses','finance_statement_lines.rate_id'=>'finance_teacher_rates',
			'finance_statement_events.statement_id'=>'finance_statements','finance_statement_events.superseded_by_statement_id'=>'finance_statements',
			'finance_statement_commands.teacher_id'=>'teachers','finance_statement_commands.statement_id'=>'finance_statements','finance_statement_commands.result_statement_id'=>'finance_statements',
			'finance_reconciliation_runs.teacher_id'=>'teachers',
			'finance_reconciliation_findings.run_id'=>'finance_reconciliation_runs','finance_reconciliation_findings.teacher_id'=>'teachers','finance_reconciliation_findings.lesson_id'=>'lessons','finance_reconciliation_findings.snapshot_id'=>'finance_lesson_snapshots','finance_reconciliation_findings.evaluation_id'=>'finance_payability_evaluations','finance_reconciliation_findings.statement_id'=>'finance_statements','finance_reconciliation_findings.line_id'=>'finance_statement_lines','finance_reconciliation_findings.rate_id'=>'finance_teacher_rates',
			'finance_reconciliation_commands.teacher_id'=>'teachers','finance_reconciliation_commands.run_id'=>'finance_reconciliation_runs','finance_reconciliation_commands.exception_id'=>'finance_exceptions','finance_reconciliation_commands.result_run_id'=>'finance_reconciliation_runs','finance_reconciliation_commands.result_exception_id'=>'finance_exceptions',
			'finance_exceptions.teacher_id'=>'teachers','finance_exceptions.lesson_id'=>'lessons','finance_exceptions.statement_id'=>'finance_statements','finance_exceptions.snapshot_id'=>'finance_lesson_snapshots',
		);
		$indexes = array(
			array('finance_policy_roots','root_key',true),
			array('finance_teacher_roots','teacher',true),
			array('finance_policies','policy_version',true),array('finance_policies','policy_effective',true),array('finance_policies','policy_status',false),
			array('finance_policy_commands','command_key_digest',true),array('finance_policy_commands','policy_key_operation',false),array('finance_policy_commands','policy_operation',false),array('finance_policy_commands','result_policy_operation',false),
			array('finance_teacher_rates','uid',true),array('finance_teacher_rates','reference_code',true),array('finance_teacher_rates','scope_version',true),array('finance_teacher_rates','teacher_scope_slot',true),array('finance_teacher_rates','teacher_status',false),array('finance_teacher_rates','course_scope',false),array('finance_teacher_rates','effective',false),
			array('finance_teacher_rate_events','rate_sequence',true),
			array('finance_teacher_rate_commands','command_key_digest',true),array('finance_teacher_rate_commands','teacher_operation',false),array('finance_teacher_rate_commands','rate_operation',false),array('finance_teacher_rate_commands','course_scope_operation',false),array('finance_teacher_rate_commands','result_rate_operation',false),
			array('finance_lesson_snapshots','uid',true),array('finance_lesson_snapshots','reference_code',true),array('finance_lesson_snapshots','lesson_id',true),array('finance_lesson_snapshots','teacher_instant',false),array('finance_lesson_snapshots','enrolment',false),array('finance_lesson_snapshots','term',false),array('finance_lesson_snapshots','teacher_assignment',false),array('finance_lesson_snapshots','course',false),array('finance_lesson_snapshots','rate',false),array('finance_lesson_snapshots','schedule_version',false),array('finance_lesson_snapshots','intro_policy',false),
			array('finance_snapshot_corrections','snapshot_sequence',true),array('finance_snapshot_corrections','snapshot_applicable',true),array('finance_snapshot_corrections','lesson',false),array('finance_snapshot_corrections','corrected_rate',false),array('finance_snapshot_corrections','superseded_by',false),
			array('finance_snapshot_commands','command_key_digest',true),array('finance_snapshot_commands','teacher_operation',false),array('finance_snapshot_commands','lesson_operation',false),array('finance_snapshot_commands','snapshot_operation',false),array('finance_snapshot_commands','correction_operation',false),array('finance_snapshot_commands','result_snapshot_operation',false),array('finance_snapshot_commands','result_correction_operation',false),
			array('finance_payability_evaluations','lesson_sequence',true),array('finance_payability_evaluations','lesson_applicable',true),array('finance_payability_evaluations','lesson_disposition',false),array('finance_payability_evaluations','snapshot',false),array('finance_payability_evaluations','delivery_outcome',false),array('finance_payability_evaluations','academy_obligation',false),array('finance_payability_evaluations','schedule_version',false),array('finance_payability_evaluations','override',false),array('finance_payability_evaluations','superseded_by',false),array('finance_payability_evaluations','evaluation_policy',false),
			array('finance_payability_overrides','lesson_sequence',true),array('finance_payability_overrides','prior_evaluation',false),array('finance_payability_overrides','result_evaluation',false),
			array('finance_payability_commands','command_key_digest',true),array('finance_payability_commands','teacher_operation',false),array('finance_payability_commands','lesson_operation',false),array('finance_payability_commands','evaluation_operation',false),array('finance_payability_commands','override_operation',false),array('finance_payability_commands','result_evaluation_operation',false),array('finance_payability_commands','result_override_operation',false),
			array('finance_statements','uid',true),array('finance_statements','reference_code',true),array('finance_statements','teacher_period_version',true),array('finance_statements','teacher_state',false),array('finance_statements','period',false),array('finance_statements','superseded_statement',false),array('finance_statements','superseded_by',false),
			array('finance_statement_lines','statement_sequence',true),array('finance_statement_lines','statement_lesson',true),array('finance_statement_lines','snapshot',false),array('finance_statement_lines','lesson',false),array('finance_statement_lines','statement_disposition',false),array('finance_statement_lines','snapshot_correction',false),array('finance_statement_lines','evaluation',false),array('finance_statement_lines','teacher',false),array('finance_statement_lines','course',false),array('finance_statement_lines','rate',false),
			array('finance_statement_events','statement_sequence',true),array('finance_statement_events','superseded_by',false),
			array('finance_statement_commands','command_key_digest',true),array('finance_statement_commands','teacher_operation',false),array('finance_statement_commands','statement_operation',false),array('finance_statement_commands','result_statement_operation',false),
			array('finance_reconciliation_runs','uid',true),array('finance_reconciliation_runs','reference_code',true),array('finance_reconciliation_runs','teacher_period',false),array('finance_reconciliation_runs','state',false),
			array('finance_reconciliation_findings','run_sequence',true),array('finance_reconciliation_findings','finding_code',false),array('finance_reconciliation_findings','teacher',false),array('finance_reconciliation_findings','lesson',false),array('finance_reconciliation_findings','snapshot',false),array('finance_reconciliation_findings','evaluation',false),array('finance_reconciliation_findings','statement',false),array('finance_reconciliation_findings','line',false),array('finance_reconciliation_findings','rate',false),
			array('finance_reconciliation_commands','command_key_digest',true),array('finance_reconciliation_commands','teacher_operation',false),array('finance_reconciliation_commands','run_operation',false),array('finance_reconciliation_commands','exception_operation',false),array('finance_reconciliation_commands','result_run_operation',false),array('finance_reconciliation_commands','result_exception_operation',false),
			array('finance_exceptions','uid',true),array('finance_exceptions','reference_code',true),array('finance_exceptions','fingerprint_state',false),array('finance_exceptions','reason_state',false),array('finance_exceptions','detected_at',false),array('finance_exceptions','teacher',false),array('finance_exceptions','lesson',false),array('finance_exceptions','statement',false),array('finance_exceptions','snapshot',false),
		);
		if($exceptionsDeduped)$indexes[]=array('finance_exceptions','open_fingerprint',true);
		if(in_array('085_teacher_statement_disbursements',(array)get_option(self::COMPLETED,array()),true)){
			$spec['finance_statement_events']=array_merge($spec['finance_statement_events'],array('amount_minor','currency','method_code','account_label','reverses_event_id','note'));
			$references['finance_statement_events.reverses_event_id']='finance_statement_events';
			$indexes[]=array('finance_statement_events','reverses_event',false);
		}
		if($statementLifecycleAuthority){
			$spec['finance_statement_events']=array_merge($spec['finance_statement_events'],array('event_uid','command_key_digest','adjustment_type','adjustment_effective_date','reference_label'));
		}
		$actorColumns = array('created_by','recorded_by','updated_by','issued_by','resolved_by');
		$forbiddenNames = array('card','iban','pan','cvc','bank','account_number','tax','vat','payout','invoice','journal','ledger','plaintext');
		foreach ( $spec as $table => $columns ) {
			$physical = $p . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) !== $physical ) throw new \RuntimeException('Migration verification failed: missing '.$table);
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $physical ) );
			if ( ! is_string( $engine ) || strcasecmp( $engine, 'InnoDB' ) !== 0 ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-U storage must use InnoDB: '.$table);
			$identity = $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE 'id'" );
			if ( ! $identity || ! self::is_bigint_unsigned_type( (string) $identity->Type ) || strtoupper( (string) $identity->Extra ) !== 'AUTO_INCREMENT' || $identity->Key !== 'PRI' ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-U identity contract: '.$table);
			foreach ( $columns as $column ) if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$column}'" ) ) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			$hasUid = (bool) $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE 'uid'" );
			$hasReference = (bool) $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE 'reference_code'" );
			if ( in_array( $table, $handleTables, true ) ) { if ( ! $hasUid || ! $hasReference ) throw new \RuntimeException('Migration verification failed: a declared handle table needs uid and reference_code: '.$table); }
			elseif ( $hasUid || $hasReference ) throw new \RuntimeException('Migration verification failed: uid/reference_code outside the five declared handle tables: '.$table);
			foreach ( $wpdb->get_results( "SHOW COLUMNS FROM {$physical}" ) as $column ) {
				$name = strtolower( (string) $column->Field );
				if ( $name === 'id' || in_array( $name, array_map( 'strtolower', $columns ), true ) ) continue;
				if ( $name === 'uid' && $hasUid ) continue;
				if ( $name === 'reference_code' && $hasReference ) continue;
				throw new \RuntimeException('Migration verification failed: undeclared Phase 2A.2-U column: '.$table.'.'.$name);
			}
			if ( ! in_array( $table, $appendOnly, true ) ) {
				foreach ( array('updated_at','updated_by','active_slot','status','state','superseded_at','superseded_by_statement_id','superseded_by_correction_id','superseded_by_evaluation_id','issued_at','issued_by','resolved_at','resolved_by','resolution_note','effective_until','result_evaluation_id') as $mutableColumn ) {
					if ( ! $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE '{$mutableColumn}'" ) ) continue;
					if ( ! in_array( $mutableColumn, $mutable[$table] ?? array(), true ) ) throw new \RuntimeException('Migration verification failed: an undeclared mutable column: '.$table.'.'.$mutableColumn);
				}
			}
			if ( in_array( $table, $appendOnly, true ) && ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE 'updated_at'" ) || $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE 'updated_by'" ) ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-U evidence must be append-only: '.$table);
			foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$physical}" ) as $column ) {
				$name = strtolower( (string) $column->Field );
				if ( str_ends_with( $name, '_reference' ) || str_ends_with( $name, '_ref' ) ) throw new \RuntimeException('Migration verification failed: a raw reference column may not exist: '.$table.'.'.$name);
				foreach ( $forbiddenNames as $forbidden ) if ( ! str_ends_with( $name, 'derivation_digest' ) && str_contains( $name, $forbidden ) ) throw new \RuntimeException('Migration verification failed: a forbidden Phase 2A.2-U column name: '.$table.'.'.$name);
			}
			foreach ( $wpdb->get_results( "SHOW COLUMNS FROM {$physical}" ) as $column ) {
				if ( strtolower( (string) $column->Type ) !== 'char(64)' ) continue;
				$mayBeNull = in_array( $table.'.'.(string) $column->Field, $digestOptional, true );
				if ( $mayBeNull ? $column->Null !== 'YES' : $column->Null !== 'NO' ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-U digest nullability: '.$table.'.'.$column->Field);
			}
			foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$physical}" ) as $column ) {
				$name = strtolower( (string) $column->Field );
				if ( $name === 'id' || ! str_ends_with( $name, '_id' ) || in_array( $name, $actorColumns, true ) ) continue;
				if ( ! self::indexLeadsWith( $physical, $name ) ) throw new \RuntimeException('Migration verification failed: a declared Phase 2A.2-U id column needs a leading index: '.$table.'.'.$name);
			}
			if ( $wpdb->get_row( "SHOW COLUMNS FROM {$physical} LIKE 'result_id'" ) ) throw new \RuntimeException('Migration verification failed: a command table may not declare a polymorphic result_id: '.$table);
			foreach ( array('_terms','_lessons','_schedules','_notifications','_payments','_ledger','_invoices','_payouts','_prices','_attendance') as $smuggled ) if ( str_ends_with( $table, $smuggled ) ) throw new \RuntimeException('Migration verification failed: a smuggled Phase 2A.2-U table: '.$table);
		}
		foreach ( $indexes as $index ) if ( ! self::has_index( $p.$index[0], $index[1], $index[2] ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-U index '.$index[0].'.'.$index[1]);
		foreach ( $references as $reference => $parent ) {
			list( $table, $column ) = explode( '.', $reference );
			$columnRow = $wpdb->get_row( "SHOW COLUMNS FROM {$p}{$table} LIKE '{$column}'" );
			if ( ! $columnRow || ! self::is_bigint_unsigned_type( (string) $columnRow->Type ) ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-U reference type '.$reference);
			if ( ! isset( $spec[ $parent ] ) && ! in_array( $parent, $externalParents, true ) ) throw new \RuntimeException('Migration verification failed: undeclared Phase 2A.2-U reference parent '.$reference);
			if ( str_contains( $parent, 'lesson_schedule_versions' ) && $parent !== 'canonical_lesson_schedule_versions' ) throw new \RuntimeException('Migration verification failed: the legacy schedule lineage is not a Phase 2A.2-U parent: '.$reference);
			$parentPhysical = $p . $parent;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $parentPhysical ) ) !== $parentPhysical ) throw new \RuntimeException('Migration verification failed: missing reference parent '.$parent);
			$parentRow = $wpdb->get_row( "SHOW COLUMNS FROM {$parentPhysical} LIKE 'id'" );
			if ( ! $parentRow || ! self::is_bigint_unsigned_type( (string) $parentRow->Type ) || strtoupper( (string) $parentRow->Extra ) !== 'AUTO_INCREMENT' || $parentRow->Key !== 'PRI' ) throw new \RuntimeException('Migration verification failed: reference parent identity '.$parent);
		}
		// Rule 10: Phase 2A.2-U owns only its declared finance tables. Later migrations may add
		// separately verified finance namespaces; do not make the older verifier reject them.
		$laterFinanceTables = array('finance_cash_accounts','finance_cash_transactions','finance_cash_transfers','finance_cash_commands','finance_cash_reconciliations','finance_cash_source_links','finance_regional_prices','finance_settings','finance_golden_hour_details','finance_manual_refund_reservations','finance_manual_refund_events','finance_statement_email_intents','finance_statement_email_attempts','finance_statement_batch_runs','finance_notification_intents','finance_remuneration_agreements','finance_remuneration_agreement_events','finance_remuneration_agreement_commands','finance_statement_versions','finance_statement_event_cash_links');
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $p . 'finance_%' ) ) as $table ) {
			$short = substr( (string) $table, strlen( $p ) );
			if ( ! isset( $spec[ $short ] ) && ! in_array( $short, $laterFinanceTables, true ) ) throw new \RuntimeException('Migration verification failed: table outside the declared Phase 2A.2-U set: '.$short);
		}
		// Rule 6: the phase owns no academic, notification, payment or accounting storage.
		foreach ( array('finance_lessons','finance_terms','finance_attendance','finance_notifications','finance_payments','finance_ledger','finance_invoices','finance_payouts','finance_prices') as $forbidden ) {
			$physical = $p . $forbidden;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $physical ) ) === $physical ) throw new \RuntimeException('Migration verification failed: Phase 2A.2-U must not own academic, notification, payment or accounting storage: '.$forbidden);
		}
		// Rule 13: exactly one global policy root, with no mutable column.
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}finance_policy_roots" ) !== 1 || (string) $wpdb->get_var( "SELECT root_key FROM {$p}finance_policy_roots LIMIT 1" ) !== 'finance_policy' ) throw new \RuntimeException('Migration verification failed: the global policy root must exist exactly once with root_key=finance_policy');
		foreach ( (array) $wpdb->get_col( "SHOW COLUMNS FROM {$p}finance_policy_roots" ) as $column ) if ( ! in_array( strtolower( (string) $column ), array('id','root_key','created_at','created_by'), true ) ) throw new \RuntimeException('Migration verification failed: the global policy root declares no mutable column');
		// Rule 5: no mutating statement is ever exposed by the declared storage.
		$seededPolicies = array('INTRO_PAYABILITY_POLICY','STUDENT_NO_SHOW_COMPENSATION_POLICY','INTERRUPTION_COMPENSATION_POLICY');
		$policyRows = (array) $wpdb->get_results( "SELECT * FROM {$p}finance_policies ORDER BY policy_key,policy_version" );
		foreach ( $policyRows as $row ) {
			if ( ! in_array( (string) $row->policy_key, array_merge( $seededPolicies, array('FINANCE_STATEMENT_TIMEZONE') ), true ) ) throw new \RuntimeException('Migration verification failed: a finance policy key outside the declared vocabulary: '.(string) $row->policy_key);
			if ( ! in_array( (string) $row->status, array('active','superseded','withdrawn'), true ) ) throw new \RuntimeException('Migration verification failed: a finance policy status outside the declared vocabulary');
			if ( $row->effective_from === null || (string) $row->effective_from === '' ) throw new \RuntimeException('Migration verification failed: a finance policy version always records its effective instant');
			if ( $row->policy_value === null || $row->value_type === null || (string) $row->policy_value === '' || (string) $row->value_type === '' ) throw new \RuntimeException('Migration verification failed: a null-valued policy version is not a legal unset representation');
			if ( (string) $row->reason_code !== 'phase_u_declared_default' && $row->reason_code !== null && ! self::finance_reason_code( (string) $row->policy_key, (string) $row->reason_code ) ) throw new \RuntimeException('Migration verification failed: a finance policy reason code outside its declared set');
		}
		// §13.5: the only rows migration 030 itself writes are the three declared seed versions — each the
		// migration's own (`recorded_by = 0`) version 1 of a declared seed key. A migration-authored row
		// outside that shape is a fourth seed, and a migration-authored row for the statement timezone key
		// means the deliberately unset key was seeded. A version an administrator records through §6.2's
		// commands — including the timezone key `record()` is the declared way to set (§10.5) — carries that
		// administrator as its author, is ordinary recorded history and is never counted as a seed.
		$seededShape = "policy_key IN ('INTRO_PAYABILITY_POLICY','STUDENT_NO_SHOW_COMPENSATION_POLICY','INTERRUPTION_COMPENSATION_POLICY') AND policy_version=1";
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}finance_policies WHERE recorded_by=0 AND NOT ({$seededShape})" ) !== 0 ) throw new \RuntimeException('Migration verification failed: a fourth seeded finance policy row');
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}finance_policies WHERE recorded_by=0 AND policy_key='FINANCE_STATEMENT_TIMEZONE'" ) !== 0 ) throw new \RuntimeException('Migration verification failed: the statement timezone key is never seeded');
		foreach ( $seededPolicies as $key ) if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}finance_policies WHERE policy_key=%s AND policy_version=1", $key ) ) !== 1 ) throw new \RuntimeException('Migration verification failed: the declared default policy version is missing: '.$key);
		$duplicateInstant = $wpdb->get_results( "SELECT policy_key,effective_from,COUNT(*) AS total FROM {$p}finance_policies GROUP BY policy_key,effective_from HAVING total>1" );
		if ( $duplicateInstant ) throw new \RuntimeException('Migration verification failed: two finance policy versions share one effective instant');
		// Rule 8: rate scope, state and interval invariants.
		foreach ( (array) $wpdb->get_results( "SELECT id,teacher_id,scope_kind,course_scope_id,status,active_slot,effective_from,effective_until,amount_minor,currency,rate_version FROM {$p}finance_teacher_rates" ) as $rate ) {
			$scopeOk = ( (string) $rate->scope_kind === 'teacher' && (int) $rate->course_scope_id === 0 ) || ( (string) $rate->scope_kind === 'teacher_course' && (int) $rate->course_scope_id > 0 );
			if ( ! $scopeOk ) throw new \RuntimeException('Migration verification failed: a teacher rate scope violation');
			if ( ! in_array( (string) $rate->status, array('active','superseded','withdrawn'), true ) ) throw new \RuntimeException('Migration verification failed: a teacher rate status outside the declared vocabulary');
			if ( $rate->active_slot !== null && (int) $rate->active_slot === 1 && (string) $rate->status !== 'active' ) throw new \RuntimeException('Migration verification failed: a non-active teacher rate carries the live slot');
			if ( (string) $rate->status === 'withdrawn' && ( $rate->active_slot !== null || $rate->effective_until === null ) ) throw new \RuntimeException('Migration verification failed: a withdrawn teacher rate keeps a live slot or an open interval');
			if ( (int) $rate->rate_version < 1 || (int) $rate->amount_minor < 0 ) throw new \RuntimeException('Migration verification failed: a teacher rate shape violation');
		}
		$liveRateScopes = $wpdb->get_results( "SELECT teacher_id,scope_kind,course_scope_id,COUNT(*) AS total FROM {$p}finance_teacher_rates WHERE active_slot=1 GROUP BY teacher_id,scope_kind,course_scope_id HAVING total>1" );
		if ( $liveRateScopes ) throw new \RuntimeException('Migration verification failed: two live teacher rate rows share one scope');
		$rateOverlaps = $wpdb->get_results( "SELECT a.id AS left_id,b.id AS right_id FROM {$p}finance_teacher_rates a INNER JOIN {$p}finance_teacher_rates b ON a.teacher_id=b.teacher_id AND a.scope_kind=b.scope_kind AND a.course_scope_id=b.course_scope_id AND a.id<b.id WHERE a.effective_from<COALESCE(b.effective_until,'9999-12-31 23:59:59') AND b.effective_from<COALESCE(a.effective_until,'9999-12-31 23:59:59') LIMIT 1" );
		if ( $rateOverlaps ) throw new \RuntimeException('Migration verification failed: two teacher rate intervals overlap');
		// Rule 7: statement, line, correction and evaluation shapes.
		foreach ( (array) $wpdb->get_results( "SELECT state,issued_at,issued_by,pending_line_count,period_timezone,period_label,timezone_policy_version,period_start_utc,period_end_utc FROM {$p}finance_statements" ) as $statement ) {
			if ( ! in_array( (string) $statement->state, array('draft','issued','paid','reversed','superseded','withdrawn'), true ) ) throw new \RuntimeException('Migration verification failed: a statement state outside the declared vocabulary');
			$issued = in_array((string) $statement->state, array('issued','paid','reversed','superseded'), true);
			if ( $issued !== ( $statement->issued_at !== null && $statement->issued_by !== null ) ) throw new \RuntimeException('Migration verification failed: a statement state and its issuance evidence disagree');
			if ( in_array((string) $statement->state, array('issued','paid','reversed'), true) && (int) $statement->pending_line_count !== 0 ) throw new \RuntimeException('Migration verification failed: an issued statement carries a pending line');
			$triple = array( $statement->period_timezone !== null, $statement->period_label !== null, $statement->timezone_policy_version !== null );
			if ( count( array_unique( $triple ) ) !== 1 ) throw new \RuntimeException('Migration verification failed: a statement timezone triple is partially recorded');
			if ( in_array((string) $statement->state, array('issued','paid','reversed'), true) && $statement->period_timezone === null ) throw new \RuntimeException('Migration verification failed: an issued statement records its timezone triple');
			if ( (string) $statement->period_end_utc <= (string) $statement->period_start_utc ) throw new \RuntimeException('Migration verification failed: a statement period is not a half-open range');
		}
		$overlappingLive = $wpdb->get_results( "SELECT a.id AS left_id,b.id AS right_id FROM {$p}finance_statements a INNER JOIN {$p}finance_statements b ON a.teacher_id=b.teacher_id AND a.id<b.id AND a.state IN ('draft','issued','paid') AND b.state IN ('draft','issued','paid') WHERE a.period_start_utc<b.period_end_utc AND b.period_start_utc<a.period_end_utc LIMIT 1" );
		if ( $overlappingLive ) throw new \RuntimeException('Migration verification failed: two live statements of one Teacher overlap');
		foreach ( (array) $wpdb->get_results( "SELECT line.id AS line_id,line.lesson_id AS line_lesson,snapshot.lesson_id AS snapshot_lesson,evaluation.snapshot_id AS evaluation_snapshot,line.snapshot_id AS line_snapshot FROM {$p}finance_statement_lines line LEFT JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.id=line.snapshot_id LEFT JOIN {$p}finance_payability_evaluations evaluation ON evaluation.id=line.payability_evaluation_id" ) as $line ) {
			if ( $line->snapshot_lesson === null || (int) $line->line_lesson !== (int) $line->snapshot_lesson ) throw new \RuntimeException('Migration verification failed: a statement line names a snapshot of another Lesson');
			if ( $line->evaluation_snapshot === null || (int) $line->evaluation_snapshot !== (int) $line->line_snapshot ) throw new \RuntimeException('Migration verification failed: a statement line names an evaluation bound to another snapshot');
		}
		foreach ( (array) $wpdb->get_results( "SELECT correction.*,snapshot.lesson_kind AS snapshot_kind,snapshot.snapshot_instant_utc AS snapshot_instant FROM {$p}finance_snapshot_corrections correction LEFT JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.id=correction.snapshot_id" ) as $correction ) {
			$half = ( $correction->intro_policy_key === null ) !== ( $correction->intro_policy_version === null );
			if ( $half ) throw new \RuntimeException('Migration verification failed: a snapshot correction carries a half-set intro policy pair');
			if ( $correction->snapshot_kind === null ) throw new \RuntimeException('Migration verification failed: a snapshot correction names a missing snapshot');
			if ( (string) $correction->snapshot_kind === 'introductory' && (string) $correction->intro_policy_key !== 'INTRO_PAYABILITY_POLICY' ) throw new \RuntimeException('Migration verification failed: a snapshot correction disagrees with the Lesson kind it corrects');
			if ( (string) $correction->snapshot_kind !== 'introductory' && $correction->intro_policy_key !== null ) throw new \RuntimeException('Migration verification failed: a non-introductory snapshot correction records an intro policy pair');
		}
		$evaluationCorruption = $wpdb->get_results( "SELECT lesson_id,COUNT(*) AS applicable FROM {$p}finance_payability_evaluations WHERE applicable_slot=1 GROUP BY lesson_id HAVING applicable>1" );
		if ( $evaluationCorruption ) throw new \RuntimeException('Migration verification failed: a Lesson carries two applicable payability evaluations');
		// Rule 11: every recorded reason/finding code is a member of its declared set.
		foreach ( (array) $wpdb->get_col( "SELECT reason_code FROM {$p}finance_exceptions WHERE reason_code IS NOT NULL" ) as $code ) if ( ! self::finance_exception_reason( (string) $code ) ) throw new \RuntimeException('Migration verification failed: a finance exception reason code outside its declared set: '.(string) $code);
		foreach ( (array) $wpdb->get_col( "SELECT finding_code FROM {$p}finance_reconciliation_findings" ) as $code ) if ( ! self::finance_finding_code( (string) $code ) ) throw new \RuntimeException('Migration verification failed: a reconciliation finding code outside its declared set: '.(string) $code);
		// Rule 14: no policy version may have stolen the coverage of a recorded dependent Finance fact.
		$coverages = array();
		foreach ( (array) $wpdb->get_results( "SELECT snapshot.intro_policy_key AS policy_key,snapshot.intro_policy_version AS policy_version,snapshot.snapshot_instant_utc AS consumed_instant FROM {$p}finance_lesson_snapshots snapshot WHERE snapshot.intro_policy_key IS NOT NULL" ) as $fact ) $coverages[] = $fact;
		foreach ( (array) $wpdb->get_results( "SELECT correction.intro_policy_key AS policy_key,correction.intro_policy_version AS policy_version,snapshot.snapshot_instant_utc AS consumed_instant FROM {$p}finance_snapshot_corrections correction INNER JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.id=correction.snapshot_id WHERE correction.intro_policy_key IS NOT NULL" ) as $fact ) $coverages[] = $fact;
		foreach ( (array) $wpdb->get_results( "SELECT evaluation.policy_key AS policy_key,evaluation.policy_version AS policy_version,snapshot.snapshot_instant_utc AS consumed_instant FROM {$p}finance_payability_evaluations evaluation INNER JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.id=evaluation.snapshot_id WHERE evaluation.policy_key IS NOT NULL" ) as $fact ) $coverages[] = $fact;
		foreach ( (array) $wpdb->get_results( "SELECT 'FINANCE_STATEMENT_TIMEZONE' AS policy_key,statement.timezone_policy_version AS policy_version,statement.created_at AS consumed_instant FROM {$p}finance_statements statement WHERE statement.timezone_policy_version IS NOT NULL" ) as $fact ) $coverages[] = $fact;
		foreach ( $coverages as $fact ) {
			$recorded = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}finance_policies WHERE policy_key=%s AND policy_version=%d", (string) $fact->policy_key, (int) $fact->policy_version ) );
			if ( ! $recorded ) throw new \RuntimeException('Migration verification failed: a recorded Finance fact names a policy version that does not exist');
			if ( (string) $recorded->effective_from > (string) $fact->consumed_instant ) throw new \RuntimeException('Migration verification failed: a recorded Finance fact names a policy version that does not cover its instant');
			$outCovering = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}finance_policies WHERE policy_key=%s AND effective_from>%s AND effective_from<=%s", (string) $fact->policy_key, (string) $recorded->effective_from, (string) $fact->consumed_instant ) );
			if ( $outCovering > 0 ) throw new \RuntimeException('Migration verification failed: a policy version out-covers a recorded dependent Finance fact');
		}
	}

	/**
	 * Schema 061 / migration 087: exactly one open `finance_exceptions` row per fingerprint.
	 *
	 * `FinanceSupport::exception()` used to read the open row and then insert, so under READ COMMITTED
	 * two concurrent evaluations of one condition could both insert. `open_fingerprint` carries the
	 * fingerprint while the row is open and is `NULL` once the row is resolved, so a unique index on it
	 * admits exactly one open row per fingerprint and never constrains the resolved history that follows.
	 *
	 * Pre-existing open duplicates are reconciled before the index exists, and are never deleted: the
	 * earliest row survives as the open row and absorbs the duplicates' occurrence counts and latest
	 * seen instant, every later duplicate is closed as `resolved` with a note naming the survivor, and
	 * one `platform_audit_events` row records each merged duplicate. Resolved rows, their audit rows,
	 * and any reconciliation command that names an exception id are left exactly as they were.
	 */
	private static function install_finance_exception_dedupe():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $table=$p.'finance_exceptions';
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'open_fingerprint'")){
			if($wpdb->query("ALTER TABLE {$table} ADD COLUMN open_fingerprint char(64) NULL AFTER fingerprint")===false)throw new \RuntimeException('Finance exception dedupe migration failed: '.$wpdb->last_error);
		}
		self::merge_finance_exception_duplicates($table);
		if($wpdb->query("UPDATE {$table} SET open_fingerprint=NULL WHERE state<>'open' AND open_fingerprint IS NOT NULL")===false)throw new \RuntimeException('Finance exception dedupe clear failed: '.$wpdb->last_error);
		if($wpdb->query("UPDATE {$table} SET open_fingerprint=fingerprint WHERE state='open' AND (open_fingerprint IS NULL OR open_fingerprint<>fingerprint)")===false)throw new \RuntimeException('Finance exception dedupe backfill failed: '.$wpdb->last_error);
		if(!self::has_index($table,'open_fingerprint',true)){
			if($wpdb->query("ALTER TABLE {$table} ADD UNIQUE KEY open_fingerprint(open_fingerprint)")===false)throw new \RuntimeException('Finance exception dedupe index migration failed: '.$wpdb->last_error);
		}
	}

	/**
	 * Close later open rows that share one fingerprint instead of deleting them.
	 *
	 * The earliest row keeps its id, its own evidence and its audit trail; it absorbs the merged rows'
	 * occurrence counts and latest seen instant. Each merged row becomes `resolved` (and releases its
	 * open-fingerprint slot) with a note naming the survivor, so its row and every reference to its id
	 * remain valid, and one digest-keyed audit row on the survivor records the merge. Idempotent: a
	 * repeat finds no open duplicate.
	 */
	private static function merge_finance_exception_duplicates(string $table):void{
		global $wpdb;
		$groups=(array)$wpdb->get_results("SELECT fingerprint,MIN(id) AS keep_id,COUNT(*) AS total FROM {$table} WHERE state='open' GROUP BY fingerprint HAVING total>1");
		if($groups===array())return;
		$now=gmdate('Y-m-d H:i:s');
		foreach($groups as $group){
			$keep=(int)$group->keep_id; $fingerprint=(string)$group->fingerprint;
			$duplicates=(array)$wpdb->get_results($wpdb->prepare("SELECT id,reference_code,occurrence_count,last_seen_at FROM {$table} WHERE state='open' AND fingerprint=%s AND id<>%d ORDER BY id",$fingerprint,$keep));
			$occurrences=0; $lastSeen=null;
			foreach($duplicates as $duplicate){
				$mergedId=(int)$duplicate->id;
				$occurrences+=(int)$duplicate->occurrence_count;
				if($lastSeen===null||(string)$duplicate->last_seen_at>$lastSeen)$lastSeen=(string)$duplicate->last_seen_at;
				$note=substr('Duplicate merged into exception #'.$keep.' during reconciliation',0,190);
				if($wpdb->query($wpdb->prepare("UPDATE {$table} SET state='resolved',open_fingerprint=NULL,resolved_at=%s,resolved_by=0,resolution_note=%s,updated_at=%s,updated_by=0 WHERE id=%d AND state='open'",$now,$note,$now,$mergedId))===false)throw new \RuntimeException('Finance exception duplicate reconciliation failed: '.$wpdb->last_error);
				self::audit_finance_exception_merge($keep,$mergedId,$duplicate->reference_code,$now);
			}
			$sql=$lastSeen===null
				?$wpdb->prepare("UPDATE {$table} SET occurrence_count=occurrence_count+%d WHERE id=%d",$occurrences,$keep)
				:$wpdb->prepare("UPDATE {$table} SET occurrence_count=occurrence_count+%d,last_seen_at=GREATEST(last_seen_at,%s) WHERE id=%d",$occurrences,$lastSeen,$keep);
			if($wpdb->query($sql)===false)throw new \RuntimeException('Finance exception duplicate merge failed: '.$wpdb->last_error);
		}
	}

	/** One digest-keyed, amount-free and identity-only record of one merged duplicate. */
	private static function audit_finance_exception_merge(int $keepId,int $mergedId,?string $reference,string $occurredAt):void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$key=hash('sha256','finance_exception_dedupe:'.$keepId.':'.$mergedId);
		if($wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}platform_audit_events WHERE idempotency_key=%s",$key))!==null)return;
		$detail='merged_exception_id='.$mergedId.';reference='.($reference===null||$reference===''?'none':$reference);
		$wpdb->insert($p.'platform_audit_events',array(
			'aggregate_type'=>'finance_exceptions','aggregate_id'=>$keepId,'event_type'=>'exception_duplicate_merged',
			'actor_type'=>'system','actor_id'=>null,'reason_code'=>null,'safe_detail'=>substr($detail,0,190),
			'idempotency_key'=>$key,'occurred_at'=>$occurredAt,
		));
		if($wpdb->last_error!=='')throw new \RuntimeException('Finance exception merge audit failed: '.$wpdb->last_error);
	}

	/** Fail closed unless the open-fingerprint scope is present, unique and consistent with each row. */
	private static function verify_finance_exception_dedupe_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $table=$p.'finance_exceptions';
		$column=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'open_fingerprint'");
		if(!$column||strtolower((string)$column->Type)!=='char(64)'||$column->Null!=='YES')throw new \RuntimeException('Migration verification failed: finance exception open fingerprint column');
		if(!self::has_index($table,'open_fingerprint',true))throw new \RuntimeException('Migration verification failed: finance exception open fingerprint must be unique');
		if((int)$wpdb->get_var("SELECT COUNT(*) FROM (SELECT fingerprint FROM {$table} WHERE state='open' GROUP BY fingerprint HAVING COUNT(*)>1) duplicated")!==0)throw new \RuntimeException('Migration verification failed: two open finance exceptions share one fingerprint');
		$inconsistent=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE (state='open' AND (open_fingerprint IS NULL OR open_fingerprint<>fingerprint)) OR (state<>'open' AND open_fingerprint IS NOT NULL)");
		if($inconsistent!==0)throw new \RuntimeException('Migration verification failed: finance exception open fingerprint disagrees with its state');
	}

	/** §5.4: the declared reason-code views, mirrored for the verifier without loading the application layer. */
	private static function finance_exception_reason(string $code):bool{
		return in_array( $code, array(
			'finance_vocabulary_member_not_allowed','finance_parent_not_declared','finance_parent_not_live','finance_policy_key_not_allowed',
			'finance_policy_version_conflict','finance_policy_effective_from_missing','finance_policy_value_type_invalid','finance_policy_timeline_overlap',
			'policy_effective_from_precedes_recorded_consumption','finance_policy_unset','policy_unset_for_statement_period','rate_missing_for_lesson',
			'ambiguous_teacher_rate','teacher_rate_timeline_overlap','teacher_rate_timeline_gap','teacher_rate_state_not_resolvable','rate_scope_violation',
			'rate_referenced_by_snapshot','rate_effective_from_precedes_snapshot','occurrence_anchor_missing','finance_lesson_kind_not_allowed',
			'finance_amount_not_exact','snapshot_lesson_not_finalised','snapshot_missing_for_lesson','snapshot_derivation_mismatch','snapshot_correction_incomplete',
			'command_replay_conflict','payability_pending','payability_conflicts_with_delivery_fact','payability_supersession_conflict',
			'payability_override_target_invalid','statement_period_too_long','statement_period_not_elapsed','statement_period_overlap',
			'statement_state_transition_conflict','statement_supersession_required','statement_reversal_required','statement_totals_mismatch','statement_derivation_mismatch',
			'statement_owner_mismatch','statement_timezone_representation_invalid','statement_payment_instant_invalid','statement_payment_evidence_invalid',
			'lesson_stated_twice','lesson_not_finalised_in_period','delivery_correction_propagation_failed','currency_mismatch_for_statement','upstream_aggregate_invalid',
			'reconciliation_finding_open','statement_reopen_conflict','statement_adjustment_invalid','statement_adjustment_exceeds_effective_payable',
			'statement_cashbook_link_missing','statement_cashbook_currency_unsupported','statement_cashbook_posting_failed',
		), true );
	}
	/** §5.2.1: the declared reconciliation finding-code view. */
	private static function finance_finding_code(string $code):bool{
		return in_array( $code, array(
			'lesson_missing_from_statement','lesson_stated_twice','lesson_not_finalised_in_period','line_amount_differs_from_recomputation',
			'statement_totals_mismatch','statement_derivation_mismatch','snapshot_missing_for_lesson','snapshot_derivation_mismatch','rate_missing_for_snapshot',
			'teacher_rate_timeline_overlap','teacher_rate_timeline_gap','payability_pending','payability_conflicts_with_delivery_fact',
			'currency_mismatch_for_statement','statement_period_overlap','lesson_archived_after_issue','delivery_outcome_changed_after_issue',
			'snapshot_corrected_after_issue','override_applied','legacy_flag_differs','provider_evidence_unmatched',
		), true );
	}
	/** §5.2.1: a version/correction/event reason is an operator reason or a declared exception reason. */
	private static function finance_reason_code(string $key,string $code):bool{
		if ( in_array( $code, array('phase_u_declared_default','operator_recorded_error','operator_decision','operator_evidence_correction'), true ) ) return true;
		return self::finance_exception_reason( $code );
	}

	/** Schema 55: prospective recording/research decisions only; no provider, asset or capture table. */
	private static function install_recording_decision_authority():void{global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();foreach(array(
"CREATE TABLE {$p}recording_notice_versions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,audience_code varchar(64) NOT NULL,language_code char(2) NOT NULL,version_number int unsigned NOT NULL,publication_state varchar(16) NOT NULL,body_text longtext NOT NULL,text_digest char(64) NOT NULL,published_at datetime NULL,expires_at datetime NULL,withdrawn_at datetime NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY audience_language_version(audience_code,language_code,version_number),KEY publication(audience_code,language_code,publication_state),KEY current_notice(audience_code,language_code,publication_state,expires_at,withdrawn_at)) ENGINE=InnoDB $c",
"CREATE TABLE {$p}recording_decisions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,subject_type varchar(16) NOT NULL,subject_id bigint unsigned NOT NULL,guardian_actor_user_id bigint unsigned NULL,purpose_code varchar(32) NOT NULL,decision_code varchar(16) NOT NULL,notice_version_id bigint unsigned NOT NULL,notice_uid char(26) NOT NULL,notice_audience_code varchar(64) NOT NULL,notice_language_code char(2) NOT NULL,notice_version_number int unsigned NOT NULL,notice_text_digest char(64) NOT NULL,evidence_key_version varchar(64) NOT NULL,evidence_digest char(64) NOT NULL,decided_at datetime NOT NULL,decided_by_user_id bigint unsigned NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY subject_purpose(subject_type,subject_id,purpose_code,decided_at),KEY guardian_actor(guardian_actor_user_id)) ENGINE=InnoDB $c",
"CREATE TABLE {$p}recording_decision_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,domain varchar(48) NOT NULL,operation varchar(24) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,result_decision_id bigint unsigned NOT NULL,result_state varchar(16) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY command_key_digest(command_key_digest)) ENGINE=InnoDB $c"
)as$sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Recording decision migration failed: '.$wpdb->last_error);}}
	/** Fail closed unless the append-only decision authority is exactly the declared shape. */
	private static function verify_recording_decision_authority_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$spec=array(
			'recording_notice_versions'=>array('required'=>array('uid','audience_code','language_code','version_number','publication_state','body_text','text_digest','created_at','created_by'),'optional'=>array('published_at','expires_at','withdrawn_at')),
			'recording_decisions'=>array('required'=>array('uid','subject_type','subject_id','purpose_code','decision_code','notice_version_id','notice_uid','notice_audience_code','notice_language_code','notice_version_number','notice_text_digest','evidence_key_version','evidence_digest','decided_at','decided_by_user_id','created_at'),'optional'=>array('guardian_actor_user_id')),
			'recording_decision_commands'=>array('required'=>array('uid','domain','operation','command_key_digest','command_payload_digest','result_decision_id','result_state','created_at','created_by'),'optional'=>array()),
		);
		foreach($spec as$table=>$shape){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: '.$table.' must use InnoDB');
			foreach($shape['required']as$column){$row=$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'");if(!$row)throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);if($row->Null!=='NO')throw new \RuntimeException('Migration verification failed: required recording decision column nullable '.$table.'.'.$column);}
			foreach($shape['optional']as$column){$row=$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'");if(!$row)throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);if($row->Null!=='YES')throw new \RuntimeException('Migration verification failed: optional recording decision column must be nullable '.$table.'.'.$column);}
			foreach(array('updated_at','deleted_at')as$forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$forbidden}'"))throw new \RuntimeException('Migration verification failed: recording decision evidence must be append-only '.$table.'.'.$forbidden);
		}
		foreach(array(
			array('recording_notice_versions','uid',true,array('uid')),
			array('recording_notice_versions','audience_language_version',true,array('audience_code','language_code','version_number')),
			array('recording_notice_versions','publication',false,array('audience_code','language_code','publication_state')),
			array('recording_notice_versions','current_notice',false,array('audience_code','language_code','publication_state','expires_at','withdrawn_at')),
			array('recording_decisions','uid',true,array('uid')),
			array('recording_decisions','subject_purpose',false,array('subject_type','subject_id','purpose_code','decided_at')),
			array('recording_decisions','guardian_actor',false,array('guardian_actor_user_id')),
			array('recording_decision_commands','uid',true,array('uid')),
			array('recording_decision_commands','command_key_digest',true,array('command_key_digest')),
		)as$x)if(!self::has_index_columns($p.$x[0],$x[1],$x[2],$x[3]))throw new \RuntimeException('Migration verification failed: recording decision index '.$x[0].'.'.$x[1]);
	}

	/**
	 * Consent lifecycle authority (migration 066).
	 *
	 * Additive only. It extends the existing append-only decision evidence with authority/scope
	 * references, adds a purpose registry, dataset manifest, recording-authorisation evidence and a
	 * durable processing queue. It never backfills a consent decision and never enables capture.
	 */
	private static function install_consent_lifecycle_authority():void{
		global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		$decision_columns=array(
			'guardian_authority_grant_id'=>'bigint unsigned NULL',
			'guardian_authority_version'=>'int unsigned NULL',
			'consent_statement_digest'=>'char(64) NULL',
			'evidence_action'=>"varchar(32) NOT NULL DEFAULT 'explicit_submission'",
			'collection_channel'=>"varchar(48) NOT NULL DEFAULT 'portal_settings'",
			'workflow_code'=>"varchar(48) NOT NULL DEFAULT 'portal_consent'",
			'scope_code'=>"varchar(48) NOT NULL DEFAULT 'future_lessons'",
			'supersedes_decision_id'=>'bigint unsigned NULL',
			'withdrawal_of_decision_id'=>'bigint unsigned NULL',
			'lesson_id'=>'bigint unsigned NULL',
			'enrolment_id'=>'bigint unsigned NULL',
			'effective_from'=>'datetime NULL',
			'effective_until'=>'datetime NULL',
		);
		foreach($decision_columns as$name=>$definition)if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}recording_decisions LIKE '{$name}'")&&$wpdb->query("ALTER TABLE {$p}recording_decisions ADD COLUMN {$name} {$definition}")===false)throw new \RuntimeException('Consent lifecycle migration failed: recording_decisions.'.$name);
		foreach(array(
			array('consent_decision_scope',false,array('subject_type','subject_id','purpose_code','scope_code','effective_until')),
			array('consent_guardian_grant',false,array('guardian_authority_grant_id')),
			array('consent_withdrawal',false,array('withdrawal_of_decision_id')),
			array('consent_lesson',false,array('lesson_id')),
		)as$x)if(!self::has_index_columns($p.'recording_decisions',$x[0],$x[1],$x[2])&&$wpdb->query('ALTER TABLE '.$p.'recording_decisions ADD KEY '.$x[0].'('.implode(',',$x[2]).')')===false)throw new \RuntimeException('Consent lifecycle migration failed: decision index '.$x[0]);
		$notice_columns=array('approval_state'=>"varchar(16) NOT NULL DEFAULT 'approved'",'approved_at'=>'datetime NULL','approved_by'=>'bigint unsigned NULL');
		foreach($notice_columns as$name=>$definition)if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}recording_notice_versions LIKE '{$name}'")&&$wpdb->query("ALTER TABLE {$p}recording_notice_versions ADD COLUMN {$name} {$definition}")===false)throw new \RuntimeException('Consent lifecycle migration failed: recording_notice_versions.'.$name);
		$tables=array(
			"CREATE TABLE {$p}consent_purposes (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,purpose_code varchar(64) NOT NULL,subject_scope varchar(16) NOT NULL,notice_audience_code varchar(64) NOT NULL,title_en varchar(191) NOT NULL,title_fa varchar(191) NOT NULL,optional_purpose tinyint(1) NOT NULL DEFAULT 1,guardian_allowed tinyint(1) NOT NULL DEFAULT 0,required_for_recording tinyint(1) NOT NULL DEFAULT 0,required_for_dataset tinyint(1) NOT NULL DEFAULT 0,scope_code varchar(48) NOT NULL,definition_version int unsigned NOT NULL DEFAULT 1,state varchar(16) NOT NULL DEFAULT 'active',created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY purpose_code(purpose_code),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}consent_recording_authorisations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,schedule_version_id bigint unsigned NULL,teacher_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,purpose_code varchar(64) NOT NULL,outcome varchar(24) NOT NULL,reason_code varchar(64) NOT NULL,teacher_decision_id bigint unsigned NULL,student_decision_id bigint unsigned NULL,guardian_decision_id bigint unsigned NULL,guardian_authority_grant_id bigint unsigned NULL,teacher_notice_uid char(26) NULL,student_notice_uid char(26) NULL,teacher_notice_version int unsigned NULL,student_notice_version int unsigned NULL,evidence_digest char(64) NOT NULL,evaluated_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY lesson_evidence(lesson_id,schedule_version_id,purpose_code,evidence_digest),KEY lesson_outcome(lesson_id,outcome),KEY student_outcome(student_id,outcome),KEY teacher_outcome(teacher_id,outcome)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}consent_dataset_items (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,dataset_key varchar(64) NOT NULL,dataset_version varchar(32) NOT NULL,source_recording_id varchar(96) NOT NULL,lesson_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,content_digest char(64) NOT NULL,consent_evidence_digest char(64) NOT NULL,teacher_decision_id bigint unsigned NULL,student_decision_id bigint unsigned NULL,guardian_decision_id bigint unsigned NULL,eligibility_result varchar(24) NOT NULL,eligibility_reason varchar(64) NOT NULL,ingested_at datetime NULL,processing_lineage text NULL,storage_reference varchar(255) NULL,pseudonym_subject char(64) NOT NULL,exclusion_state varchar(24) NOT NULL DEFAULT 'none',excluded_at datetime NULL,exclusion_reason varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY dataset_source(dataset_key,source_recording_id),KEY eligibility(eligibility_result,exclusion_state),KEY lesson(lesson_id),KEY student(student_id),KEY teacher(teacher_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}consent_processing_jobs (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,job_key_digest char(64) NOT NULL,job_type varchar(48) NOT NULL,subject_type varchar(16) NOT NULL,subject_id bigint unsigned NOT NULL,purpose_code varchar(64) NOT NULL,source_kind varchar(32) NOT NULL,source_id bigint unsigned NOT NULL,state varchar(16) NOT NULL,attempts int unsigned NOT NULL DEFAULT 0,max_attempts int unsigned NOT NULL DEFAULT 5,available_at datetime NOT NULL,lease_token_digest char(64) NULL,leased_at datetime NULL,lease_expires_at datetime NULL,last_error_code varchar(64) NULL,result_code varchar(64) NULL,completed_at datetime NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,updated_at datetime NOT NULL,updated_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY job_key_digest(job_key_digest),KEY claimable(state,available_at),KEY subject_job(subject_type,subject_id,job_type),KEY lease(lease_expires_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}consent_processing_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,job_id bigint unsigned NULL,dataset_item_id bigint unsigned NULL,subject_type varchar(16) NOT NULL,subject_id bigint unsigned NOT NULL,purpose_code varchar(64) NOT NULL,event_type varchar(48) NOT NULL,reason_code varchar(64) NULL,evidence_digest char(64) NOT NULL,occurred_at datetime NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),KEY job_event(job_id,event_type),KEY subject_event(subject_type,subject_id,event_type),KEY dataset_event(dataset_item_id,event_type)) ENGINE=InnoDB $c",
		);
		foreach($tables as$sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Consent lifecycle migration failed: '.$wpdb->last_error);}
		$now=gmdate('Y-m-d H:i:s');
		$purposes=array(
			array('teacher_terms','teacher','teacher_terms','Teacher recorded-work terms','شرایط کار ضبط‌شدهٔ مدرس',0,0,1,0,'recorded_work_terms'),
			array('teacher_lesson_recording','teacher','teacher_lesson_recording','Teacher lesson recording consent','رضایت ضبط کلاس مدرس',1,0,1,1,'future_lessons'),
			array('teacher_research_model_training','teacher','teacher_research_model_training','Teacher machine-learning research consent','رضایت پژوهش و آموزش مدل مدرس',1,0,0,1,'research_dataset'),
			array('lesson_recording','student','student_lesson_recording','Student lesson recording consent','رضایت ضبط کلاس هنرجو',1,1,1,1,'future_lessons'),
			array('research_model_training','student','student_research_model_training','Student machine-learning research consent','رضایت پژوهش و آموزش مدل هنرجو',1,1,0,1,'research_dataset'),
			array('privacy_terms','any','privacy_terms','Privacy policy acknowledgement','تأیید سیاست حفظ حریم خصوصی',0,1,0,0,'privacy_acknowledgement'),
		);
		foreach($purposes as$purpose){
			$wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$p}consent_purposes (uid,purpose_code,subject_scope,notice_audience_code,title_en,title_fa,optional_purpose,guardian_allowed,required_for_recording,required_for_dataset,scope_code,definition_version,state,created_at,created_by,updated_at,updated_by) VALUES (%s,%s,%s,%s,%s,%s,%d,%d,%d,%d,%s,1,'active',%s,0,%s,0)",strtoupper(substr(hash('sha256','consent-purpose:'.$purpose[0]),0,26)),$purpose[0],$purpose[1],$purpose[2],$purpose[3],$purpose[4],$purpose[5],$purpose[6],$purpose[7],$purpose[8],$purpose[9],$now,$now));
			if($wpdb->last_error!=='')throw new \RuntimeException('Consent lifecycle migration failed: consent purpose '.$purpose[0]);
		}
	}

	/** Fail closed unless the additive consent lifecycle is exactly the declared shape. */
	private static function verify_consent_lifecycle_authority_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$decision_columns=array('guardian_authority_grant_id','guardian_authority_version','consent_statement_digest','evidence_action','collection_channel','workflow_code','scope_code','supersedes_decision_id','withdrawal_of_decision_id','lesson_id','enrolment_id','effective_from','effective_until');
		foreach($decision_columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}recording_decisions LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: consent decision column '.$column);
		foreach(array('approval_state','approved_at','approved_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}recording_notice_versions LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: consent notice column '.$column);
		$tables=array(
			'consent_purposes'=>array('uid','purpose_code','subject_scope','notice_audience_code','title_en','title_fa','optional_purpose','guardian_allowed','required_for_recording','required_for_dataset','scope_code','definition_version','state','created_at','created_by','updated_at','updated_by'),
			'consent_recording_authorisations'=>array('uid','lesson_id','teacher_id','student_id','purpose_code','outcome','reason_code','evidence_digest','evaluated_at','created_at','created_by'),
			'consent_dataset_items'=>array('uid','dataset_key','dataset_version','source_recording_id','lesson_id','teacher_id','student_id','content_digest','consent_evidence_digest','eligibility_result','eligibility_reason','pseudonym_subject','exclusion_state','created_at','created_by','updated_at','updated_by'),
			'consent_processing_jobs'=>array('uid','job_key_digest','job_type','subject_type','subject_id','purpose_code','source_kind','source_id','state','attempts','max_attempts','available_at','created_at','created_by','updated_at','updated_by'),
			'consent_processing_events'=>array('uid','subject_type','subject_id','purpose_code','event_type','evidence_digest','occurred_at','created_at','created_by'),
		);
		foreach($tables as$table=>$columns){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: '.$table.' must use InnoDB');
			foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			foreach(array('deleted_at')as$forbidden)if($wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$forbidden}'"))throw new \RuntimeException('Migration verification failed: consent evidence must be append-only '.$table);
		}
		foreach(array(
			array('consent_purposes','uid',true,array('uid')),
			array('consent_purposes','purpose_code',true,array('purpose_code')),
			array('consent_recording_authorisations','uid',true,array('uid')),
			array('consent_recording_authorisations','lesson_evidence',true,array('lesson_id','schedule_version_id','purpose_code','evidence_digest')),
			array('consent_dataset_items','uid',true,array('uid')),
			array('consent_dataset_items','dataset_source',true,array('dataset_key','source_recording_id')),
			array('consent_processing_jobs','uid',true,array('uid')),
			array('consent_processing_jobs','job_key_digest',true,array('job_key_digest')),
			array('consent_processing_jobs','claimable',false,array('state','available_at')),
			array('consent_processing_events','uid',true,array('uid')),
		)as$x)if(!self::has_index_columns($p.$x[0],$x[1],$x[2],$x[3]))throw new \RuntimeException('Migration verification failed: consent index '.$x[0].'.'.$x[1]);
		$required=array('teacher_terms','teacher_lesson_recording','teacher_research_model_training','lesson_recording','research_model_training','privacy_terms');
		foreach($required as$purpose)if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}consent_purposes WHERE purpose_code=%s AND state='active'",$purpose))!==1)throw new \RuntimeException('Migration verification failed: consent purpose '.$purpose);
		// Evidence is append-only: a pre-existing decision is never assigned a consent decision by upgrade.
		$orphan=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}recording_decisions d LEFT JOIN {$p}consent_purposes p ON p.purpose_code=d.purpose_code WHERE p.id IS NULL");
		if($orphan>0)throw new \RuntimeException('Migration verification failed: consent decision purpose is not registered');
	}

	/**
	 * Delnavazan recording and Pi archival authority (Schema 067 / migration 067).
	 *
	 * Additive only. It creates the canonical recording lifecycle, append-only event evidence, a
	 * durable provider-command outbox, independently verified archive confirmations and playback
	 * audit. It does not backfill consent, assign a recording to an existing lesson, create a media
	 * object or enable capture/research export.
	 */
	private static function install_recording_archive_authority():void{
		global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}recordings (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,lesson_id bigint unsigned NOT NULL,schedule_version_id bigint unsigned NOT NULL,schedule_version_uid char(26) NOT NULL,teacher_id bigint unsigned NOT NULL,student_id bigint unsigned NOT NULL,teacher_uid char(26) NOT NULL,student_uid char(26) NOT NULL,enrolment_id bigint unsigned NULL,term_id bigint unsigned NULL,authorisation_evidence_id bigint unsigned NOT NULL,authorisation_digest char(64) NOT NULL,policy_reference varchar(191) NULL,notice_reference varchar(191) NULL,provider varchar(24) NOT NULL DEFAULT 'livekit',provider_egress_id varchar(191) NULL,content_version int unsigned NOT NULL DEFAULT 1,lifecycle_state varchar(32) NOT NULL,media_format varchar(24) NULL,video_codec varchar(32) NULL,audio_codec varchar(32) NULL,duration_ms bigint unsigned NULL,width smallint unsigned NULL,height smallint unsigned NULL,source_bytes bigint unsigned NULL,source_sha256 char(64) NULL,authoritative_location varchar(24) NOT NULL DEFAULT 'vps',archive_object_key varchar(512) NULL,archive_node_identity varchar(191) NULL,legal_hold_state varchar(16) NOT NULL DEFAULT 'none',disposition_state varchar(32) NOT NULL DEFAULT 'none',quarantine_reason_code varchar(64) NULL,failure_reason_code varchar(64) NULL,capture_started_at datetime NULL,finalised_at datetime NULL,verified_at datetime NULL,archived_at datetime NULL,vps_deleted_at datetime NULL,version bigint unsigned NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY lesson_schedule_version(lesson_id,schedule_version_id),UNIQUE KEY provider_egress(provider_egress_id),KEY lifecycle_state(lifecycle_state),KEY lesson_state(lesson_id,lifecycle_state),KEY teacher_state(teacher_id,lifecycle_state),KEY student_state(student_id,lifecycle_state),KEY legal_hold(legal_hold_state),KEY updated_at(updated_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recording_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,recording_id bigint unsigned NOT NULL,content_version int unsigned NOT NULL,event_type varchar(64) NOT NULL,expected_state varchar(32) NULL,resulting_state varchar(32) NOT NULL,idempotency_key char(64) NOT NULL,payload_digest char(64) NOT NULL,actor_type varchar(16) NOT NULL,actor_id bigint unsigned NULL,source varchar(24) NOT NULL,reason_code varchar(64) NULL,evidence_json mediumtext NULL,occurred_at datetime NOT NULL,received_at datetime NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY idempotency_key(idempotency_key),KEY recording_event(recording_id,event_type),KEY recording_state(recording_id,resulting_state),KEY event_type(event_type),KEY occurred_at(occurred_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recording_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,recording_id bigint unsigned NOT NULL,content_version int unsigned NOT NULL,command_type varchar(32) NOT NULL,idempotency_key char(64) NOT NULL,payload_digest char(64) NOT NULL,payload_json mediumtext NOT NULL,expected_state varchar(32) NULL,state varchar(24) NOT NULL DEFAULT 'pending',attempts int unsigned NOT NULL DEFAULT 0,max_attempts int unsigned NOT NULL DEFAULT 8,available_at datetime NOT NULL,lease_token_digest char(64) NULL,lease_expires_at datetime NULL,last_error_code varchar(64) NULL,result_code varchar(64) NULL,completed_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,version bigint unsigned NOT NULL DEFAULT 1,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY idempotency_key(idempotency_key),KEY claimable(state,available_at),KEY recording_command(recording_id,command_type),KEY lease(lease_expires_at),KEY state(state)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recording_archive_confirmations (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,recording_id bigint unsigned NOT NULL,content_version int unsigned NOT NULL,source_bytes bigint unsigned NOT NULL,destination_bytes bigint unsigned NOT NULL,source_sha256 char(64) NOT NULL,destination_sha256 char(64) NOT NULL,archive_node_identity varchar(191) NOT NULL,destination_object_key varchar(512) NOT NULL,durable_commit_receipt varchar(191) NOT NULL,confirmation_signature varchar(512) NOT NULL,confirmation_time datetime NOT NULL,received_at datetime NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY recording_version(recording_id,content_version),KEY destination_object(destination_object_key(191)),KEY archive_node(archive_node_identity),KEY received_at(received_at)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}recording_playback_access (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,recording_id bigint unsigned NOT NULL DEFAULT 0,content_version int unsigned NOT NULL,lesson_id bigint unsigned NOT NULL DEFAULT 0,principal_type varchar(16) NOT NULL,principal_id bigint unsigned NOT NULL DEFAULT 0,grant_jti_digest char(64) NOT NULL,event_type varchar(16) NOT NULL,reason_code varchar(64) NULL,source varchar(24) NOT NULL,range_start bigint unsigned NULL,range_end bigint unsigned NULL,bytes_sent bigint unsigned NULL,occurred_at datetime NOT NULL,created_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY playback_event(recording_id,content_version,grant_jti_digest,event_type),KEY recording_event(recording_id,event_type),KEY principal_event(principal_type,principal_id,event_type),KEY occurred_at(occurred_at)) ENGINE=InnoDB $c",
		);
		foreach($tables as$sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('Recording archive migration failed: '.$wpdb->last_error);}
	}

	/** Fail closed unless the additive recording/archive authority has exactly its declared shape. */
	private static function verify_recording_archive_authority_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$spec=array(
			'recordings'=>array('uid','lesson_id','schedule_version_id','schedule_version_uid','teacher_id','student_id','teacher_uid','student_uid','enrolment_id','term_id','authorisation_evidence_id','authorisation_digest','policy_reference','notice_reference','provider','provider_egress_id','content_version','lifecycle_state','media_format','video_codec','audio_codec','duration_ms','width','height','source_bytes','source_sha256','authoritative_location','archive_object_key','archive_node_identity','legal_hold_state','disposition_state','quarantine_reason_code','failure_reason_code','capture_started_at','finalised_at','verified_at','archived_at','vps_deleted_at','version','created_at','updated_at'),
			'recording_events'=>array('uid','recording_id','content_version','event_type','expected_state','resulting_state','idempotency_key','payload_digest','actor_type','actor_id','source','reason_code','evidence_json','occurred_at','received_at','created_at'),
			'recording_commands'=>array('uid','recording_id','content_version','command_type','idempotency_key','payload_digest','payload_json','expected_state','state','attempts','max_attempts','available_at','lease_token_digest','lease_expires_at','last_error_code','result_code','completed_at','created_at','updated_at','version'),
			'recording_archive_confirmations'=>array('uid','recording_id','content_version','source_bytes','destination_bytes','source_sha256','destination_sha256','archive_node_identity','destination_object_key','durable_commit_receipt','confirmation_signature','confirmation_time','received_at','created_at'),
			'recording_playback_access'=>array('uid','recording_id','content_version','lesson_id','principal_type','principal_id','grant_jti_digest','event_type','reason_code','source','range_start','range_end','bytes_sent','occurred_at','created_at'),
		);
		foreach($spec as$table=>$columns){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: '.$table.' must use InnoDB');
			foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			foreach(array('deleted_at','raw_token','access_token','grant_token','path','file_path','secret','password')as$forbidden){$pattern=$forbidden==='deleted_at'?$forbidden:'%'.$forbidden.'%';if($wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$pattern}'"))throw new \RuntimeException('Migration verification failed: recording storage must not contain '.$forbidden.' on '.$table);}
		}
		foreach(array('recording_events','recording_archive_confirmations','recording_playback_access')as$appendOnly)if($wpdb->get_row("SHOW COLUMNS FROM {$p}{$appendOnly} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: recording evidence must stay append-only: '.$appendOnly);
		foreach(array(
			array('recordings','uid',true,array('uid')),array('recordings','lesson_schedule_version',true,array('lesson_id','schedule_version_id')),
			array('recordings','lifecycle_state',false,array('lifecycle_state')),
			array('recording_events','idempotency_key',true,array('idempotency_key')),array('recording_events','recording_event',false,array('recording_id','event_type')),
			array('recording_commands','idempotency_key',true,array('idempotency_key')),array('recording_commands','claimable',false,array('state','available_at')),
			array('recording_archive_confirmations','recording_version',true,array('recording_id','content_version')),
			array('recording_playback_access','playback_event',true,array('recording_id','content_version','grant_jti_digest','event_type')),
		)as$x)if(!self::has_index_columns($p.$x[0],$x[1],$x[2],$x[3]))throw new \RuntimeException('Migration verification failed: recording index '.$x[0].'.'.$x[1]);
		foreach(array(
			array('recordings','authorisation_digest',false),array('recordings','source_sha256',true),
			array('recording_events','idempotency_key',false),array('recording_events','payload_digest',false),
			array('recording_commands','idempotency_key',false),array('recording_commands','payload_digest',false),
			array('recording_archive_confirmations','source_sha256',false),array('recording_archive_confirmations','destination_sha256',false),
			array('recording_playback_access','grant_jti_digest',false),
		)as$shape){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");if(!$row||strtolower((string)$row->Type)!=='char(64)'||(!$shape[2]&&$row->Null!=='NO'))throw new \RuntimeException('Migration verification failed: recording digest '.$shape[0].'.'.$shape[1]);}
	}

	/**
	 * Schema 56: explicit Enrolment service area and the committed golden-hour detail record.
	 *
	 * Additive only. It creates the detail table, adds one nullable service-area field to every
	 * Enrolment, and moves any lesson-level golden-hour records previously stored in
	 * finance_settings into the dedicated table without recalculating their committed amounts.
	 */
	private static function install_golden_hour_pay_snapshot_details():void{
		global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		$enrolments=$p.'enrolments';
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$enrolments} LIKE 'service_area_key'")){
			if($wpdb->query("ALTER TABLE {$enrolments} ADD COLUMN service_area_key varchar(16) NULL AFTER schedule_timezone")===false)throw new \RuntimeException('Golden-hour service-area migration failed');
		}
		if(!self::has_index($enrolments,'service_area_key',false)){
			if($wpdb->query("ALTER TABLE {$enrolments} ADD KEY service_area_key(service_area_key)")===false)throw new \RuntimeException('Golden-hour service-area index failed');
		}
		$sql="CREATE TABLE {$p}finance_golden_hour_details (id bigint unsigned NOT NULL AUTO_INCREMENT,snapshot_id bigint unsigned NOT NULL,snapshot_correction_id bigint unsigned NOT NULL DEFAULT 0,snapshot_version_reference varchar(64) NOT NULL,lesson_id bigint unsigned NOT NULL,policy_setting_id bigint unsigned NULL,policy_setting_version int unsigned NOT NULL DEFAULT 0,policy_effective_from datetime NULL,policy_effective_until datetime NULL,service_area_key varchar(16) NULL,policy_timezone varchar(64) NULL,lesson_starts_at_utc datetime NOT NULL,lesson_ends_at_utc datetime NOT NULL,base_amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,eligible_seconds int unsigned NOT NULL,eligible_minutes int unsigned NOT NULL,window_breakdown text NOT NULL,total_bonus_minor bigint unsigned NOT NULL,committed_total_minor bigint unsigned NOT NULL,calculation_version varchar(48) NOT NULL,calculation_outcome varchar(32) NOT NULL,review_reason varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY snapshot_version_reference(snapshot_version_reference),KEY snapshot_version(snapshot_id,snapshot_correction_id),KEY lesson(lesson_id),KEY area_time(service_area_key,lesson_starts_at_utc)) ENGINE=InnoDB $c";
		dbDelta(self::dbdelta_sql($sql));
		if($wpdb->last_error!=='')throw new \RuntimeException('Golden-hour detail migration failed: '.$wpdb->last_error);
		// Move the prior lesson-level finance_settings rows, idempotently and without recalculation.
		$rows=$wpdb->get_results("SELECT * FROM {$p}finance_settings WHERE setting_key LIKE 'GOLDEN_HOUR_LESSON_%' AND setting_type='golden_hour_lesson_snapshot' ORDER BY setting_key,setting_version")?:array();
		$groups=array();foreach($rows as$row)$groups[(string)$row->setting_key][]=$row;
		foreach($groups as$key=>$versions){
			$active=null;$latest=null;
			foreach($versions as$row){
				if((string)$row->status==='active'&&$active===null)$active=$row;
				if($latest===null||(int)$row->setting_version>(int)$latest->setting_version)$latest=$row;
			}
			$active=$active??$latest;
			$activeId=$active?(int)$active->id:0;
			$usedCorrections=array();
			foreach($versions as$row){
				$data=json_decode((string)$row->setting_value,true);
				if(!is_array($data)||(int)($data['snapshot_id']??0)<1)continue;
				$snapshotId=(int)$data['snapshot_id'];
				$correctionVersion=(int)($data['correction_version']??0);
				$correctionId=0;
				if($correctionVersion>0){
					$correctionId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_snapshot_corrections WHERE snapshot_id=%d AND applicable_slot=1 ORDER BY id DESC LIMIT 1",$snapshotId));
				}
				$isActive=(int)$row->id===$activeId;
				$reference=$isActive?('S'.$snapshotId.':C'.$correctionId):('L'.(int)$row->id);
				if($isActive&&$correctionId>0&&isset($usedCorrections[$reference]))$reference='L'.(int)$row->id;
				if($correctionId>0)$usedCorrections[$reference]=true;
				if($wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_golden_hour_details WHERE snapshot_version_reference=%s",$reference))!==null)continue;
				$base=(int)($data['base_amount_minor']??0);
				$bonus=(int)($data['bonus_amount_minor']??0);
				$total=(int)($data['total_amount_minor']??($base+$bonus));
				$breakdown=array();
				if((int)($data['eligible_seconds']??0)>0&&(int)($data['bonus_basis_points']??0)>0){
					$breakdown[]=array(
						'basis_points'=>(int)$data['bonus_basis_points'],'seconds'=>(int)$data['eligible_seconds'],
						'minutes'=>(int)($data['eligible_minutes']??round(((int)$data['eligible_seconds'])/60)),
						'bonus_minor'=>$bonus,'window_start'=>(string)($data['window_start']??''),
						'window_end'=>(string)($data['window_end']??''),'weekdays'=>array_values(array_map('intval',(array)($data['weekdays']??array(1,2,3,4,5,6,7)))),
					);
				}
				$review=isset($data['review_reason'])&&$data['review_reason']!==null?(string)$data['review_reason']:null;
				if($review==='golden_hour_area_review'||$review==='golden_hour_area_ambiguous'||$review==='golden_hour_group_area_conflict')$review='service_area_required';
				$outcome=(string)($data['calculation_outcome']??($review!==null?'service_area_required':($bonus>0?'bonus_applied':((int)($data['eligible_seconds']??0)>0?'bonus_applied':'no_eligible_overlap'))));
				$wpdb->insert($p.'finance_golden_hour_details',array(
					'snapshot_id'=>$snapshotId,'snapshot_correction_id'=>$correctionId,'snapshot_version_reference'=>$reference,
					'lesson_id'=>(int)($data['lesson_id']??0),'policy_setting_id'=>isset($data['policy_setting_id'])?(int)$data['policy_setting_id']:null,
					'policy_setting_version'=>(int)($data['policy_setting_version']??0),
					'policy_effective_from'=>isset($data['policy_effective_from'])&&$data['policy_effective_from']!==null?(string)$data['policy_effective_from']:null,
					'policy_effective_until'=>isset($data['policy_effective_until'])&&$data['policy_effective_until']!==null?(string)$data['policy_effective_until']:null,
					'service_area_key'=>isset($data['area'])&&$data['area']!==null?(string)$data['area']:null,
					'policy_timezone'=>isset($data['timezone'])&&$data['timezone']!==null?(string)$data['timezone']:null,
					'lesson_starts_at_utc'=>(string)($data['lesson_starts_at_utc']??$data['lesson_start_utc']??'1970-01-01 00:00:00'),
					'lesson_ends_at_utc'=>(string)($data['lesson_ends_at_utc']??$data['lesson_end_utc']??'1970-01-01 00:00:00'),
					'base_amount_minor'=>$base,'currency'=>(string)($data['currency']??'TOM'),'eligible_seconds'=>(int)($data['eligible_seconds']??0),
					'eligible_minutes'=>(int)($data['eligible_minutes']??0),'window_breakdown'=>wp_json_encode($breakdown),
					'total_bonus_minor'=>$bonus,'committed_total_minor'=>$total,'calculation_version'=>(string)($data['rule_version']??'legacy_golden_hour_v1'),
					'calculation_outcome'=>$outcome,'review_reason'=>$review,'created_at'=>(string)$row->created_at,'created_by'=>(int)$row->created_by,
				));
				if($wpdb->last_error!=='')throw new \RuntimeException('Golden-hour legacy detail migration failed: '.$wpdb->last_error);
			}
			$wpdb->delete($p.'finance_settings',array('setting_key'=>$key,'setting_type'=>'golden_hour_lesson_snapshot'));
			if($wpdb->last_error!=='')throw new \RuntimeException('Golden-hour legacy settings cleanup failed: '.$wpdb->last_error);
		}
	}
	private static function verify_golden_hour_pay_snapshot_details_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';$table=$p.'finance_golden_hour_details';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table||strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)),'InnoDB')!==0)throw new \RuntimeException('Golden-hour detail schema verification failed');
		foreach(array('snapshot_id','snapshot_correction_id','snapshot_version_reference','lesson_id','policy_setting_id','policy_setting_version','policy_effective_from','policy_effective_until','service_area_key','policy_timezone','lesson_starts_at_utc','lesson_ends_at_utc','base_amount_minor','currency','eligible_seconds','eligible_minutes','window_breakdown','total_bonus_minor','committed_total_minor','calculation_version','calculation_outcome','review_reason','created_at','created_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Golden-hour detail schema verification failed: '.$column);
		if(!self::has_index_columns($table,'snapshot_version_reference',true,array('snapshot_version_reference')))throw new \RuntimeException('Golden-hour detail unique snapshot reference missing');
		if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'updated_at'"))throw new \RuntimeException('Golden-hour detail rows must be immutable');
		$column=$wpdb->get_row("SHOW COLUMNS FROM {$p}enrolments LIKE 'service_area_key'");if(!$column||strtolower((string)$column->Type)!=='varchar(16)'||$column->Null!=='YES')throw new \RuntimeException('Golden-hour Enrolment service-area field missing');
		if(!self::has_index($p.'enrolments','service_area_key',false))throw new \RuntimeException('Golden-hour Enrolment service-area index missing');
		$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}enrolments WHERE service_area_key IS NOT NULL AND service_area_key NOT IN ('AU','EU','GB','NA_EAST','NA_WEST')");if($invalid!==0)throw new \RuntimeException('Golden-hour Enrolment service-area vocabulary is invalid');
		$duplicate=(int)$wpdb->get_var("SELECT COUNT(*) FROM (SELECT snapshot_version_reference FROM {$table} GROUP BY snapshot_version_reference HAVING COUNT(*)>1) duplicates");if($duplicate!==0)throw new \RuntimeException('Golden-hour duplicate snapshot detail');
	}

	/**
	 * Schema 57: the additional global Iran/Asia-Tehran golden-hour policy provenance.
	 *
	 * Additive only. Existing detail rows keep their committed amounts and receive the window
	 * definition their own recorded legacy breakdown already names. A row whose legacy record cannot
	 * name a readable window keeps no definition instead of an invented blank one; the pay path
	 * refuses that row and the repair migration reports it, so no committed bonus is recalculated
	 * from a window the record does not contain.
	 */
	private static function install_golden_hour_iran_global():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';$table=$p.'finance_golden_hour_details';
		$columns=array(
			'global_policy_setting_id'=>"bigint unsigned NULL AFTER policy_effective_until",
			'global_policy_setting_version'=>"int unsigned NOT NULL DEFAULT 0 AFTER global_policy_setting_id",
			'global_policy_effective_from'=>"datetime NULL AFTER global_policy_setting_version",
			'global_policy_effective_until'=>"datetime NULL AFTER global_policy_effective_from",
			'global_policy_timezone'=>"varchar(64) NULL AFTER global_policy_effective_until",
			'window_definitions'=>"mediumtext NULL AFTER window_breakdown",
		);
		foreach($columns as$name=>$definition){
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$name}'")){
				if($wpdb->query("ALTER TABLE {$table} ADD COLUMN {$name} {$definition}")===false)throw new \RuntimeException('Golden-hour Iran global migration failed: '.$name);
			}
		}
		$rows=$wpdb->get_results("SELECT id,service_area_key,policy_timezone,window_breakdown,window_definitions FROM {$table} WHERE window_definitions IS NULL OR window_definitions=''")?:array();
		foreach($rows as$row){
			$definitions=self::golden_hour_window_definitions_from_breakdown(
				json_decode((string)$row->window_breakdown,true),
				(string)($row->service_area_key??''),
				(string)($row->policy_timezone??'')
			);
			if($definitions===null)continue;
			$wpdb->update($table,array('window_definitions'=>wp_json_encode($definitions)),array('id'=>(int)$row->id));
			if($wpdb->last_error!=='')throw new \RuntimeException('Golden-hour window-definition migration failed');
		}
	}

	/**
	 * Deterministic restoration of a legacy window definition from its already recorded breakdown.
	 *
	 * Only the exact legacy start, finish, weekdays, percentage, service area and timezone can be
	 * restored; a group that does not name all of them returns null so the caller reports the row
	 * instead of inventing a window. This is the one shared derivation the migration, the repair and
	 * the read path may use.
	 *
	 * @return list<array{source:string,timezone:string,weekdays:list<int>,start:string,end:string,bonus_basis_points:int}>|null
	 */
	private static function golden_hour_window_definitions_from_breakdown(mixed $breakdown,string $source,string $timezone):?array{
		return \Delnavazan\Platform\Core\Application\Finance\GoldenHourWindowDefinition::fromBreakdown($breakdown,$source,$timezone);
	}

	/**
	 * Migration 088: repair recorded golden-hour window definitions that the earlier derivation left
	 * incomplete, and report the rows that cannot be restored without inventing a window.
	 *
	 * Idempotent and additive. It only ever fills a missing or unreadable `window_definitions` field
	 * from that row's own recorded legacy breakdown, never touches base, bonus, eligible or committed
	 * amounts, and never rewrites a definition that already reads. A paying row whose definition
	 * cannot be restored is left unrecorded, so the pay path refuses it (one controlled code naming
	 * the policy version and the window) and this migration records one audit event for the operator
	 * to correct.
	 */
	private static function install_golden_hour_window_definition_repair():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';$table=$p.'finance_golden_hour_details';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Golden-hour window-definition repair requires the detail table');
		$now=gmdate('Y-m-d H:i:s');
		// Read every recorded detail once in bounded pages and decide in PHP, so a definition that is
		// malformed inside a valid JSON array is inspected as carefully as a missing one.
		$last=0;
		do{
			$rows=$wpdb->get_results($wpdb->prepare("SELECT id,lesson_id,snapshot_id,snapshot_correction_id,policy_setting_version,global_policy_setting_version,service_area_key,policy_timezone,window_breakdown,window_definitions,eligible_seconds FROM {$table} WHERE id>%d ORDER BY id ASC LIMIT 500",$last))?:array();
			foreach($rows as$row){
				$last=(int)$row->id;
				$id=(int)$row->id;
				$recorded=json_decode((string)($row->window_definitions??''),true);
				if(self::golden_hour_window_definitions_read($recorded,(string)($row->policy_timezone??'')))continue;
				$restored=self::golden_hour_window_definitions_from_breakdown(
					json_decode((string)$row->window_breakdown,true),
					(string)($row->service_area_key??''),
					(string)($row->policy_timezone??'')
				);
				$label='policy_version='.(int)$row->policy_setting_version.';global_policy_version='.(int)$row->global_policy_setting_version.';lesson_id='.(int)$row->lesson_id.';window='.self::golden_hour_window_shape($recorded);
				if($restored===null){
					// A detail that recorded no eligible second restates zero from its own facts, so only a
					// paying row is reported for operator correction.
					if((int)$row->eligible_seconds>0){
						\Delnavazan\Platform\Core\Application\Finance\FinanceSupport::audit('finance_golden_hour_details',$id,'golden_hour_window_definition_review_required',0,'golden-hour-window-review:'.$id,null,$now,substr($label,0,190));
					}
					continue;
				}
				if($wpdb->update($table,array('window_definitions'=>wp_json_encode($restored)),array('id'=>$id))===false)throw new \RuntimeException('Golden-hour window-definition repair failed');
				\Delnavazan\Platform\Core\Application\Finance\FinanceSupport::audit('finance_golden_hour_details',$id,'golden_hour_window_definitions_repaired',0,'golden-hour-window-repair:'.$id,null,$now,substr($label.';repaired_windows='.count($restored),0,190));
			}
		}while(count($rows)===500);
	}

	/** Whether a recorded definition list is complete, so the repair never rewrites a readable row. */
	private static function golden_hour_window_definitions_read(mixed $recorded,string $timezone):bool{
		if(!is_array($recorded))return false;
		foreach($recorded as$definition){
			if(!\Delnavazan\Platform\Core\Application\Finance\GoldenHourWindowDefinition::complete($definition,$timezone))return false;
		}
		return true;
	}

	/** The recorded window identity used by the repair audit: the exact times that could not be read. */
	private static function golden_hour_window_shape(mixed $recorded):string{
		if(!is_array($recorded)||$recorded===array())return 'not_recorded';
		$parts=array();
		foreach(array_values($recorded)as$index=>$definition){
			if(!is_array($definition)){ $parts[]='#'.($index+1).':not-a-window'; continue; }
			$blank=static fn(mixed $value):string=>is_string($value)&&$value!==''?$value:'<blank>';
			$parts[]='#'.($index+1).':'.$blank($definition['start']??null).'-'.$blank($definition['end']??null).' '.$blank($definition['timezone']??null);
		}
		return implode('|',$parts);
	}

	private static function verify_golden_hour_iran_global_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';$table=$p.'finance_golden_hour_details';
		foreach(array('global_policy_setting_id','global_policy_setting_version','global_policy_effective_from','global_policy_effective_until','global_policy_timezone','window_definitions')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Golden-hour Iran global schema verification failed: '.$column);
		$version=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'global_policy_setting_version'");
		if(!$version||preg_match('/^(?:int|bigint)(?:\(\d+\))? unsigned$/',strtolower(trim((string)$version->Type)))!==1||$version->Null!=='NO')throw new \RuntimeException('Golden-hour Iran global policy version shape is invalid');
		$timezone=$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'global_policy_timezone'");
		if(!$timezone||strtolower((string)$timezone->Type)!=='varchar(64)'||$timezone->Null!=='YES')throw new \RuntimeException('Golden-hour Iran global timezone shape is invalid');
		if(!self::has_index_columns($table,'snapshot_version_reference',true,array('snapshot_version_reference')))throw new \RuntimeException('Golden-hour detail unique snapshot reference missing');
		if($wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'updated_at'"))throw new \RuntimeException('Golden-hour detail rows must be immutable');
	}

	/**
	 * Test-mode settlement provenance (089).
	 *
	 * Provider facts carry the mode that was proven when they were ingested. Historical rows cannot be
	 * proven after the fact, so they become the explicit `unknown` value rather than being mislabelled
	 * live. Additive only: no amount, settlement, statement or ledger row is rewritten.
	 */
	private static function install_test_mode_settlement_marker():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$columns=array(
			'commercial_payment_evidence'=>'provider_key',
			'commercial_payment_facts'=>'evidence_id',
			'commercial_obligation_settlements'=>'evidence_id',
			'intro_payment_obligations'=>'provider_key',
			'intro_payment_events'=>'provider_key',
		);
		foreach($columns as$table=>$after){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Test-mode provenance requires '.$table);
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'provider_mode'")){
				if($wpdb->query("ALTER TABLE {$physical} ADD COLUMN provider_mode varchar(16) NOT NULL DEFAULT 'unknown' AFTER {$after}")===false)throw new \RuntimeException('Test-mode provenance column failed: '.$table);
			}
			if(!self::has_index($physical,'provider_mode',false)&&$wpdb->query("ALTER TABLE {$physical} ADD KEY provider_mode(provider_mode)")===false)throw new \RuntimeException('Test-mode provenance index failed: '.$table);
		}
	}

	/** The provenance column is never nullable, never empty and never a mode outside the controlled set. */
	private static function verify_test_mode_settlement_marker_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$tables=array('commercial_payment_evidence','commercial_payment_facts','commercial_obligation_settlements','intro_payment_obligations','intro_payment_events');
		foreach($tables as$table){
			$physical=$p.$table;
			$column=$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'provider_mode'");
			if(!$column||strtolower(trim((string)$column->Type))!=='varchar(16)'||$column->Null!=='NO'||strtolower(trim((string)$column->Default))!=='unknown')throw new \RuntimeException('Migration verification failed: '.$table.'.provider_mode');
			if(!self::has_index($physical,'provider_mode',false))throw new \RuntimeException('Migration verification failed: '.$table.'.provider_mode index');
			$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$physical} WHERE provider_mode NOT IN ('test','live','manual','platform','unknown')");
			if($invalid!==0)throw new \RuntimeException('Migration verification failed: '.$table.' carries an uncontrolled provider mode');
		}
		$settlementMismatch=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements s INNER JOIN {$p}commercial_payment_evidence e ON e.id=s.evidence_id WHERE e.provider_mode<>'unknown' AND s.provider_mode<>e.provider_mode");
		if($settlementMismatch!==0)throw new \RuntimeException('Migration verification failed: settlement provenance disagrees with its evidence');
		$factMismatch=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_facts f INNER JOIN {$p}commercial_payment_evidence e ON e.id=f.evidence_id WHERE e.provider_mode<>'unknown' AND f.provider_mode<>e.provider_mode");
		if($factMismatch!==0)throw new \RuntimeException('Migration verification failed: payment fact provenance disagrees with its evidence');
		$introMismatch=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}intro_payment_events ev INNER JOIN {$p}intro_payment_obligations o ON o.id=ev.intro_obligation_id WHERE o.provider_mode<>'unknown' AND ev.provider_mode NOT IN (o.provider_mode,'unknown')");
		if($introMismatch!==0)throw new \RuntimeException('Migration verification failed: intro evidence provenance disagrees with its obligation');
	}


	/**
	 * Manual refund reservation hardening (060): durable request identity, atomic balance
	 * reservation and append-only state history. Additive only; no existing evidence, settlement,
	 * review, statement or ledger row is rewritten.
	 */
	private static function install_manual_refund_reservations():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$reservations="CREATE TABLE IF NOT EXISTS {$p}finance_manual_refund_reservations (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			request_key_digest char(64) NOT NULL,
			evidence_key_digest char(64) NOT NULL,
			payload_digest char(64) NOT NULL,
			student_id bigint unsigned NOT NULL,
			purchase_id bigint unsigned NOT NULL,
			offer_id bigint unsigned NOT NULL,
			obligation_id bigint unsigned NOT NULL,
			amount_minor bigint unsigned NOT NULL,
			currency char(3) NOT NULL,
			refunded_on datetime NOT NULL,
			note text NULL,
			state varchar(24) NOT NULL,
			evidence_id bigint unsigned NULL,
			refund_review_id bigint unsigned NULL,
			failure_reason_code varchar(64) NULL,
			reservation_version int unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			created_by bigint unsigned NOT NULL,
			updated_by bigint unsigned NOT NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY request_key(request_key_digest),
			UNIQUE KEY evidence_key(evidence_key_digest),
			UNIQUE KEY payload(payload_digest),
			KEY obligation_state(obligation_id,state),
			KEY student_created(student_id,created_at)
		) ENGINE=InnoDB $c";
		$events="CREATE TABLE IF NOT EXISTS {$p}finance_manual_refund_events (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			reservation_id bigint unsigned NOT NULL,
			event_sequence int unsigned NOT NULL,
			event_type varchar(32) NOT NULL,
			from_state varchar(24) NULL,
			to_state varchar(24) NOT NULL,
			reason_code varchar(64) NOT NULL,
			evidence_id bigint unsigned NULL,
			refund_review_id bigint unsigned NULL,
			occurred_at datetime NOT NULL,
			recorded_at datetime NOT NULL,
			recorded_by bigint unsigned NOT NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY reservation_sequence(reservation_id,event_sequence),
			KEY reservation_time(reservation_id,recorded_at)
		) ENGINE=InnoDB $c";
		if($wpdb->query($reservations)===false)throw new \RuntimeException('Manual refund reservation migration failed: reservations');
		if($wpdb->query($events)===false)throw new \RuntimeException('Manual refund reservation migration failed: events');
	}

	private static function verify_manual_refund_reservations_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$reservations=$p.'finance_manual_refund_reservations'; $events=$p.'finance_manual_refund_events';
		$columns=array('uid','request_key_digest','evidence_key_digest','payload_digest','student_id','purchase_id','offer_id','obligation_id','amount_minor','currency','state','evidence_id','refund_review_id','failure_reason_code','reservation_version','created_at','updated_at','created_by','updated_by');
		foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$reservations} LIKE '{$column}'"))throw new \RuntimeException('Manual refund reservation schema verification failed: '.$column);
		foreach(array('refunded_on','note')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$reservations} LIKE '{$column}'"))throw new \RuntimeException('Manual refund reservation payload schema verification failed: '.$column);
		$eventColumns=array('uid','reservation_id','event_sequence','event_type','from_state','to_state','reason_code','evidence_id','refund_review_id','occurred_at','recorded_at','recorded_by');
		foreach($eventColumns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE '{$column}'"))throw new \RuntimeException('Manual refund event schema verification failed: '.$column);
		foreach(array(array($reservations,'uid',true,array('uid')),array($reservations,'request_key',true,array('request_key_digest')),array($reservations,'evidence_key',true,array('evidence_key_digest')),array($reservations,'payload',true,array('payload_digest')),array($events,'uid',true,array('uid')),array($events,'reservation_sequence',true,array('reservation_id','event_sequence')))as$spec){if(!self::has_index_columns($spec[0],$spec[1],$spec[2],$spec[3]))throw new \RuntimeException('Manual refund reservation index missing: '.$spec[1]);}
		if($wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE 'updated_at'"))throw new \RuntimeException('Manual refund event history must be append-only');
	}


	/** Durable statement-email intents and append-only delivery attempts (061). */
	private static function install_statement_email_outbox():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$intents="CREATE TABLE IF NOT EXISTS {$p}finance_statement_email_intents (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			statement_id bigint unsigned NOT NULL,
			teacher_id bigint unsigned NOT NULL,
			recipient_email varchar(254) NOT NULL,
			locale varchar(16) NOT NULL,
			state varchar(24) NOT NULL,
			attempt_count int unsigned NOT NULL DEFAULT 0,
			max_attempts int unsigned NOT NULL DEFAULT 5,
			next_attempt_at datetime NOT NULL,
			lease_token_digest char(64) NULL,
			lease_expires_at datetime NULL,
			last_error_code varchar(64) NULL,
			transport_accepted_at datetime NULL,
			delivered_at datetime NULL,
			intent_version int unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			created_by bigint unsigned NOT NULL,
			updated_by bigint unsigned NOT NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY statement_intent(statement_id),
			KEY state_next(state,next_attempt_at),
			KEY lease_expiry(state,lease_expires_at)
		) ENGINE=InnoDB $c";
		$attempts="CREATE TABLE IF NOT EXISTS {$p}finance_statement_email_attempts (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			intent_id bigint unsigned NOT NULL,
			attempt_sequence int unsigned NOT NULL,
			state varchar(24) NOT NULL,
			lease_token_digest char(64) NULL,
			started_at datetime NOT NULL,
			finished_at datetime NULL,
			outcome_code varchar(64) NULL,
			transport_accepted tinyint unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			created_by bigint unsigned NOT NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY intent_sequence(intent_id,attempt_sequence),
			KEY intent_time(intent_id,created_at)
		) ENGINE=InnoDB $c";
		if($wpdb->query($intents)===false)throw new \RuntimeException('Statement email outbox migration failed: intents');
		if($wpdb->query($attempts)===false)throw new \RuntimeException('Statement email outbox migration failed: attempts');
	}

	private static function verify_statement_email_outbox_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$intents=$p.'finance_statement_email_intents'; $attempts=$p.'finance_statement_email_attempts';
		foreach(array('uid','statement_id','teacher_id','recipient_email','locale','state','attempt_count','max_attempts','next_attempt_at','lease_token_digest','lease_expires_at','last_error_code','transport_accepted_at','delivered_at','intent_version','created_at','updated_at','created_by','updated_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$intents} LIKE '{$column}'"))throw new \RuntimeException('Statement email intent schema verification failed: '.$column);
		foreach(array('uid','intent_id','attempt_sequence','state','lease_token_digest','started_at','finished_at','outcome_code','transport_accepted','created_at','created_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$attempts} LIKE '{$column}'"))throw new \RuntimeException('Statement email attempt schema verification failed: '.$column);
		foreach(array(array($intents,'uid',true,array('uid')),array($intents,'statement_intent',true,array('statement_id')),array($attempts,'uid',true,array('uid')),array($attempts,'intent_sequence',true,array('intent_id','attempt_sequence')))as$spec){if(!self::has_index_columns($spec[0],$spec[1],$spec[2],$spec[3]))throw new \RuntimeException('Statement email outbox index missing: '.$spec[1]);}
		if($wpdb->get_row("SHOW COLUMNS FROM {$attempts} LIKE 'updated_at'"))throw new \RuntimeException('Statement email attempts must be append-only');
	}


	/** Durable monthly statement-batch run history (062). */
	private static function install_statement_batch_runs():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$table="CREATE TABLE IF NOT EXISTS {$p}finance_statement_batch_runs (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			run_key varchar(96) NOT NULL,
			period_month char(7) NOT NULL,
			mode varchar(24) NOT NULL,
			state varchar(24) NOT NULL,
			attempt_count int unsigned NOT NULL DEFAULT 0,
			last_error_code varchar(64) NULL,
			result_json mediumtext NULL,
			started_at datetime NULL,
			completed_at datetime NULL,
			lease_expires_at datetime NULL,
			run_version int unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			created_by bigint unsigned NOT NULL,
			updated_by bigint unsigned NOT NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY run_key(run_key),
			KEY month_mode(period_month,mode),
			KEY state_lease(state,lease_expires_at)
		) ENGINE=InnoDB $c";
		if($wpdb->query($table)===false)throw new \RuntimeException('Statement batch run migration failed');
	}
	private static function verify_statement_batch_runs_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $table=$p.'finance_statement_batch_runs';
		foreach(array('uid','run_key','period_month','mode','state','attempt_count','last_error_code','result_json','started_at','completed_at','lease_expires_at','run_version','created_at','updated_at','created_by','updated_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Statement batch run schema verification failed: '.$column);
		foreach(array(array($table,'uid',true,array('uid')),array($table,'run_key',true,array('run_key')))as$spec){if(!self::has_index_columns($spec[0],$spec[1],$spec[2],$spec[3]))throw new \RuntimeException('Statement batch run index missing: '.$spec[1]);}
	}


	/** Durable Student finance notification intents (063). */
	private static function install_finance_notification_outbox():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$table="CREATE TABLE IF NOT EXISTS {$p}finance_notification_intents (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			event_key varchar(191) NOT NULL,
			kind varchar(48) NOT NULL,
			student_id bigint unsigned NOT NULL,
			recipient_email varchar(254) NOT NULL,
			locale varchar(16) NOT NULL,
			subject varchar(255) NOT NULL,
			body text NOT NULL,
			state varchar(24) NOT NULL,
			attempt_count int unsigned NOT NULL DEFAULT 0,
			max_attempts int unsigned NOT NULL DEFAULT 5,
			next_attempt_at datetime NOT NULL,
			lease_token_digest char(64) NULL,
			lease_expires_at datetime NULL,
			last_error_code varchar(64) NULL,
			transport_accepted_at datetime NULL,
			delivered_at datetime NULL,
			intent_version int unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			created_by bigint unsigned NOT NULL,
			updated_by bigint unsigned NOT NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY event_key(event_key),
			KEY state_next(state,next_attempt_at),
			KEY lease_expiry(state,lease_expires_at)
		) ENGINE=InnoDB $c";
		if($wpdb->query($table)===false)throw new \RuntimeException('Finance notification outbox migration failed');
	}
	private static function verify_finance_notification_outbox_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $table=$p.'finance_notification_intents';
		foreach(array('uid','event_key','kind','student_id','recipient_email','locale','subject','body','state','attempt_count','max_attempts','next_attempt_at','lease_token_digest','lease_expires_at','last_error_code','transport_accepted_at','delivered_at','intent_version','created_at','updated_at','created_by','updated_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Finance notification schema verification failed: '.$column);
		foreach(array(array($table,'uid',true,array('uid')),array($table,'event_key',true,array('event_key')))as$spec){if(!self::has_index_columns($spec[0],$spec[1],$spec[2],$spec[3]))throw new \RuntimeException('Finance notification index missing: '.$spec[1]);}
	}

	/**
	 * Teacher induction progress (064).
	 *
	 * Additive educational state only. It is deliberately separate from teacher_onboarding_states:
	 * completing a tutorial never activates, blocks, demotes or offboards a Teacher. One row per
	 * (teacher_id, module_id) makes repeated completion requests idempotent at the storage boundary.
	 * No invitation secret, provider token, finance value or free-text teacher content is stored.
	 */
	private static function install_teacher_induction_progress():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$table="CREATE TABLE IF NOT EXISTS {$p}teacher_induction_progress (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			teacher_id bigint unsigned NOT NULL,
			module_id varchar(48) NOT NULL,
			state varchar(16) NOT NULL DEFAULT 'in_progress',
			content_version int unsigned NOT NULL DEFAULT 1,
			acknowledged_version int unsigned NOT NULL DEFAULT 0,
			completed_at datetime NULL,
			last_visited_at datetime NULL,
			version bigint unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			created_by bigint unsigned NULL,
			updated_by bigint unsigned NULL,
			PRIMARY KEY(id),
			UNIQUE KEY teacher_module(teacher_id,module_id),
			KEY teacher_state(teacher_id,state),
			KEY completed_at(completed_at)
		) ENGINE=InnoDB $c";
		if($wpdb->query($table)===false)throw new \RuntimeException('Teacher induction progress migration failed');
	}
	private static function verify_teacher_induction_progress_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $table=$p.'teacher_induction_progress';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Teacher induction progress table is missing');
		foreach(array('teacher_id','module_id','state','content_version','acknowledged_version','completed_at','last_visited_at','version','created_at','updated_at','created_by','updated_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Teacher induction schema verification failed: '.$column);
		foreach(array(array($table,'teacher_module',true,array('teacher_id','module_id')),array($table,'teacher_state',false,array('teacher_id','state')))as$spec){if(!self::has_index_columns($spec[0],$spec[1],$spec[2],$spec[3]))throw new \RuntimeException('Teacher induction index missing: '.$spec[1]);}
	}

	/**
	 * Teacher private class notes (073).
	 *
	 * A note belongs to exactly one canonical occurrence and its owning Teacher. The row is never
	 * exposed through a Student read model, provider projection, notification or finance value. The
	 * unique lesson/schedule key makes repeated saves idempotent at the storage boundary.
	 */
	private static function install_teacher_lesson_notes():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$table="CREATE TABLE IF NOT EXISTS {$p}teacher_lesson_notes (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			uid char(26) NOT NULL,
			lesson_id bigint unsigned NOT NULL,
			schedule_version_id bigint unsigned NOT NULL,
			teacher_id bigint unsigned NOT NULL,
			student_id bigint unsigned NOT NULL,
			note_text text NULL,
			note_version int unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			created_by bigint unsigned NOT NULL,
			updated_at datetime NOT NULL,
			updated_by bigint unsigned NOT NULL,
			PRIMARY KEY(id),
			UNIQUE KEY uid(uid),
			UNIQUE KEY teacher_lesson(teacher_id,lesson_id),
			KEY teacher_student(teacher_id,student_id),
			KEY teacher_updated(teacher_id,updated_at),
			KEY lesson_id(lesson_id)
		) ENGINE=InnoDB $c";
		if($wpdb->query($table)===false)throw new \RuntimeException('Teacher lesson notes migration failed');
	}
	private static function verify_teacher_lesson_notes_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_'; $table=$p.'teacher_lesson_notes';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table))!==$table)throw new \RuntimeException('Teacher lesson notes table is missing');
		$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
		if(!is_string($engine)||strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('Teacher lesson notes must use InnoDB');
		foreach(array('uid','lesson_id','schedule_version_id','teacher_id','student_id','note_text','note_version','created_at','created_by','updated_at','updated_by')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE '{$column}'"))throw new \RuntimeException('Teacher lesson notes schema verification failed: '.$column);
		foreach(array(array($table,'uid',true,array('uid')),array($table,'teacher_lesson',true,array('teacher_id','lesson_id')),array($table,'teacher_student',false,array('teacher_id','student_id')),array($table,'teacher_updated',false,array('teacher_id','updated_at')),array($table,'lesson_id',false,array('lesson_id')))as$spec){if(!self::has_index_columns($spec[0],$spec[1],$spec[2],$spec[3]))throw new \RuntimeException('Teacher lesson notes index missing: '.$spec[1]);}
	}

	/**
	 * God Mode / Super Tester (074).
	 *
	 * A permanent, explicitly classified testing capability. The designated WordPress user is
	 * authorised by user id, capability and verified email digest; no assignable role is created.
	 * Test sessions are a dedicated aggregate so they cannot become a canonical Lesson, Enrolment,
	 * Term, attendance case, Finance snapshot or provider payment by accident. Test classification
	 * is carried on the session for the whole lifecycle, independently of current permissions.
	 *
	 * Additive only. Existing production rows receive activity_type=production by column default.
	 */
	private static function install_god_mode_super_tester():void{
		global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}god_mode_authorisations (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				wordpress_user_id bigint unsigned NOT NULL,
				email_digest char(64) NOT NULL,
				state varchar(16) NOT NULL,
				capability_version varchar(16) NOT NULL,
				granted_at datetime NOT NULL,
				granted_by bigint unsigned NOT NULL,
				revoked_at datetime NULL,
				revoked_by bigint unsigned NULL,
				revocation_reason varchar(64) NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY(id),
				UNIQUE KEY uid(uid),
				UNIQUE KEY wordpress_user(wordpress_user_id),
				KEY state(state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}god_mode_sessions (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				reference_code varchar(32) NOT NULL,
				scenario_code varchar(64) NOT NULL,
				mode varchar(16) NOT NULL,
				status varchar(24) NOT NULL,
				activity_type varchar(16) NOT NULL DEFAULT 'test',
				result varchar(32) NOT NULL DEFAULT 'not_tested',
				teacher_id bigint unsigned NOT NULL,
				student_id bigint unsigned NOT NULL,
				instrument_id bigint unsigned NULL,
				course_id bigint unsigned NULL,
				title varchar(191) NOT NULL,
				description text NULL,
				schedule_timezone varchar(64) NOT NULL,
				local_wall_date date NOT NULL,
				local_wall_time time NOT NULL,
				starts_at_utc datetime NOT NULL,
				ends_at_utc datetime NOT NULL,
				duration_minutes smallint unsigned NOT NULL,
				recording_requested tinyint NOT NULL DEFAULT 0,
				recording_state varchar(24) NOT NULL DEFAULT 'not_requested',
				meet_state varchar(24) NOT NULL DEFAULT 'not_requested',
				classroom_id bigint unsigned NULL,
				conflict_acknowledged tinyint NOT NULL DEFAULT 0,
				conflict_summary text NULL,
				notification_plan varchar(191) NULL,
				workflow_state varchar(24) NULL,
				current_stage varchar(48) NOT NULL DEFAULT 'booking_created',
				failure_stage varchar(48) NULL,
				last_error_code varchar(64) NULL,
				retention_days smallint unsigned NOT NULL DEFAULT 30,
				purge_eligible_at datetime NULL,
				archived_at datetime NULL,
				completed_at datetime NULL,
				created_by bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				updated_by bigint unsigned NOT NULL,
				PRIMARY KEY(id),
				UNIQUE KEY uid(uid),
				UNIQUE KEY reference_code(reference_code),
				KEY teacher_starts(teacher_id,starts_at_utc),
				KEY status_starts(status,starts_at_utc),
				KEY scenario_code(scenario_code),
				KEY activity_type(activity_type),
				KEY purge_eligible(purge_eligible_at)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}god_mode_session_events (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				session_id bigint unsigned NOT NULL,
				stage varchar(48) NOT NULL,
				state varchar(24) NOT NULL,
				correlation_id varchar(64) NULL,
				evidence_json longtext NULL,
				provider_status int NULL,
				provider_error_class varchar(64) NULL,
				error_code varchar(64) NULL,
				error_detail varchar(255) NULL,
				retryable tinyint NOT NULL DEFAULT 0,
				occurred_at datetime NOT NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY(id),
				UNIQUE KEY uid(uid),
				KEY session_stage(session_id,stage,id),
				KEY created_at(created_at)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}god_mode_scenario_runs (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				scenario_code varchar(64) NOT NULL,
				session_id bigint unsigned NULL,
				state varchar(24) NOT NULL,
				result_summary text NULL,
				evidence_json longtext NULL,
				failed_stage varchar(48) NULL,
				started_at datetime NOT NULL,
				finished_at datetime NULL,
				created_by bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY(id),
				UNIQUE KEY uid(uid),
				KEY scenario_started(scenario_code,started_at),
				KEY session_id(session_id),
				KEY state(state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}god_mode_audit_events (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				wordpress_user_id bigint unsigned NOT NULL,
				action varchar(64) NOT NULL,
				target_kind varchar(32) NOT NULL,
				target_id bigint unsigned NULL,
				reason_code varchar(64) NOT NULL,
				safe_detail text NULL,
				request_fingerprint_digest char(64) NOT NULL,
				occurred_at datetime NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY(id),
				UNIQUE KEY uid(uid),
				KEY user_time(wordpress_user_id,occurred_at),
				KEY action_time(action,occurred_at),
				KEY target(target_kind,target_id)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}god_mode_notification_tests (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				session_id bigint unsigned NULL,
				scenario_run_id bigint unsigned NULL,
				channel varchar(16) NOT NULL,
				recipient_kind varchar(16) NOT NULL,
				recipient_digest char(64) NOT NULL,
				template_key varchar(64) NOT NULL,
				state varchar(24) NOT NULL,
				provider_key varchar(32) NULL,
				outcome_code varchar(64) NULL,
				failure_class varchar(24) NULL,
				fallback_used tinyint NOT NULL DEFAULT 0,
				fallback_condition_verified tinyint NOT NULL DEFAULT 0,
				provider_reference_digest char(64) NULL,
				attempted_at datetime NOT NULL,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL,
				PRIMARY KEY(id),
				UNIQUE KEY uid(uid),
				KEY session_channel(session_id,channel),
				KEY state(state),
				KEY created_at(created_at)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}god_mode_participant_mappings (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				session_id bigint unsigned NOT NULL,
				participant_digest char(64) NOT NULL,
				participant_type varchar(16) NOT NULL,
				role varchar(16) NOT NULL,
				state varchar(16) NOT NULL,
				verified_at datetime NOT NULL,
				verified_by bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY(id),
				UNIQUE KEY uid(uid),
				UNIQUE KEY session_digest(session_id,participant_digest),
				KEY session_role(session_id,role,state)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}god_mode_cleanup_receipts (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				session_id bigint unsigned NOT NULL,
				action varchar(24) NOT NULL,
				classification varchar(16) NOT NULL,
				affected_counts_json text NULL,
				retained_evidence_json text NULL,
				executed_at datetime NOT NULL,
				executed_by bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY(id),
				UNIQUE KEY uid(uid),
				KEY session_id(session_id),
				KEY executed_at(executed_at)
			) ENGINE=InnoDB $c"
		);
		foreach($tables as $sql){dbDelta(self::dbdelta_sql($sql));if($wpdb->last_error!=='')throw new \RuntimeException('God Mode migration failed: '.$wpdb->last_error);}
		// Explicit test classification on the existing aggregates. A later test-aware policy can
		// exclude these rows without depending on which user currently holds the capability.
		foreach(array('lessons','enrolments','booking_requests') as $table){
			foreach(array('activity_type'=>"varchar(16) NOT NULL DEFAULT 'production'",'god_mode_session_id'=>'bigint unsigned NULL') as $column=>$definition){
				if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '{$column}'")&&$wpdb->query("ALTER TABLE {$p}{$table} ADD COLUMN {$column} {$definition}")===false)throw new \RuntimeException('God Mode classification column failed: '.$table.'.'.$column);
			}
			if(!self::has_index($p.$table,'activity_type',false)&&$wpdb->query("ALTER TABLE {$p}{$table} ADD KEY activity_type(activity_type)")===false)throw new \RuntimeException('God Mode classification index failed: '.$table);
		}
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}meet_classrooms LIKE 'test_session_id'")&&$wpdb->query("ALTER TABLE {$p}meet_classrooms ADD COLUMN test_session_id bigint unsigned NULL")===false)throw new \RuntimeException('God Mode classroom identity column failed');
		if(!$wpdb->get_row("SHOW INDEX FROM {$p}meet_classrooms WHERE Key_name='test_session_active'")&&$wpdb->query("ALTER TABLE {$p}meet_classrooms ADD UNIQUE KEY test_session_active(test_session_id,active_slot)")===false)throw new \RuntimeException('God Mode classroom identity index failed');
		self::bootstrap_god_mode_authorisation();
	}

	/**
	 * Resolve the designated account once and grant the dedicated user capability.
	 *
	 * The grant is by verified WordPress user id. The email is used only for the initial
	 * designation lookup; the stored digest is re-checked on every authority decision and the
	 * account must still hold manage_options. No role is created and no other user is touched.
	 */
	private static function bootstrap_god_mode_authorisation():void{
		$email='hamed.moqadasi@yahoo.com';
		$user=function_exists('get_user_by')?get_user_by('email',$email):null;
		if(!$user||empty($user->ID))return;
		$userId=(int)$user->ID;
		if(!user_can($user,'manage_options'))return;
		$digest=self::god_mode_email_digest($email);
		if($digest==='')return;
		global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
		$existing=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}god_mode_authorisations WHERE wordpress_user_id=%d",$userId));
		if($existing&&(string)$existing->state==='revoked'){
			if($user->has_cap('dzn_access_god_mode'))$user->remove_cap('dzn_access_god_mode');
			return;
		}
		update_option('dzn_god_mode_super_tester_user_id',$userId,false);
		update_option('dzn_god_mode_super_tester_email_digest',$digest,false);
		if(!$user->has_cap('dzn_access_god_mode'))$user->add_cap('dzn_access_god_mode');
		if($existing){
			$wpdb->update($p.'god_mode_authorisations',array('email_digest'=>$digest,'updated_at'=>$now),array('id'=>(int)$existing->id));
			return;
		}
		$wpdb->insert($p.'god_mode_authorisations',array('uid'=>\Delnavazan\Platform\Core\Support\Identifier::uid(),'wordpress_user_id'=>$userId,'email_digest'=>$digest,'state'=>'active','capability_version'=>'god_mode_v1','granted_at'=>$now,'granted_by'=>0,'revoked_at'=>null,'revoked_by'=>null,'revocation_reason'=>null,'created_at'=>$now,'updated_at'=>$now));
	}
	private static function god_mode_email_digest(string $email):string{
		$email=strtolower(trim($email));
		if($email==='')return '';
		return hash_hmac('sha256','god-mode-email:'.$email,function_exists('wp_salt')?wp_salt('dzn_god_mode'):'dzn-god-mode-local');
	}
	private static function verify_god_mode_super_tester_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$tables=array(
			'god_mode_authorisations'=>array('uid','wordpress_user_id','email_digest','state','capability_version','granted_at','granted_by','revoked_at','revoked_by','revocation_reason','created_at','updated_at'),
			'god_mode_sessions'=>array('uid','reference_code','scenario_code','mode','status','activity_type','result','teacher_id','student_id','instrument_id','course_id','title','description','schedule_timezone','local_wall_date','local_wall_time','starts_at_utc','ends_at_utc','duration_minutes','recording_requested','recording_state','meet_state','classroom_id','conflict_acknowledged','conflict_summary','notification_plan','workflow_state','current_stage','failure_stage','last_error_code','retention_days','purge_eligible_at','archived_at','completed_at','created_by','created_at','updated_at','updated_by'),
			'god_mode_session_events'=>array('uid','session_id','stage','state','correlation_id','evidence_json','provider_status','provider_error_class','error_code','error_detail','retryable','occurred_at','created_at','created_by'),
			'god_mode_scenario_runs'=>array('uid','scenario_code','session_id','state','result_summary','evidence_json','failed_stage','started_at','finished_at','created_by','created_at','updated_at'),
			'god_mode_audit_events'=>array('uid','wordpress_user_id','action','target_kind','target_id','reason_code','safe_detail','request_fingerprint_digest','occurred_at','created_at'),
			'god_mode_notification_tests'=>array('uid','session_id','scenario_run_id','channel','recipient_kind','recipient_digest','template_key','state','provider_key','outcome_code','failure_class','fallback_used','fallback_condition_verified','provider_reference_digest','attempted_at','created_at','created_by'),
			'god_mode_cleanup_receipts'=>array('uid','session_id','action','classification','affected_counts_json','retained_evidence_json','executed_at','executed_by','created_at'),
			'god_mode_participant_mappings'=>array('uid','session_id','participant_digest','participant_type','role','state','verified_at','verified_by','created_at','updated_at')
		);
		foreach($tables as $table=>$columns){$physical=$p.$table;if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('God Mode migration verification failed: missing '.$table);if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('God Mode migration verification failed: '.$table.' must use InnoDB');foreach($columns as $column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('God Mode migration verification failed: missing '.$table.'.'.$column);}
		foreach(array(array('god_mode_authorisations','wordpress_user',true,array('wordpress_user_id')),array('god_mode_sessions','reference_code',true,array('reference_code')),array('god_mode_sessions','teacher_starts',false,array('teacher_id','starts_at_utc')),array('god_mode_sessions','status_starts',false,array('status','starts_at_utc')),array('god_mode_session_events','session_stage',false,array('session_id','stage','id')),array('god_mode_scenario_runs','scenario_started',false,array('scenario_code','started_at')),array('god_mode_audit_events','user_time',false,array('wordpress_user_id','occurred_at')),array('god_mode_notification_tests','session_channel',false,array('session_id','channel')),array('god_mode_cleanup_receipts','session_id',false,array('session_id')),array('god_mode_participant_mappings','session_digest',true,array('session_id','participant_digest')),array('god_mode_participant_mappings','session_role',false,array('session_id','role','state')))as$spec)if(!self::has_index_columns($p.$spec[0],$spec[1],$spec[2],$spec[3]))throw new \RuntimeException('God Mode migration verification failed: index '.$spec[1]);
		foreach(array('lessons','enrolments','booking_requests')as$table)foreach(array('activity_type','god_mode_session_id')as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '{$column}'"))throw new \RuntimeException('God Mode migration verification failed: classification column '.$table.'.'.$column);
		if(!$wpdb->get_row("SHOW COLUMNS FROM {$p}meet_classrooms LIKE 'test_session_id'"))throw new \RuntimeException('God Mode migration verification failed: meet classroom test identity');
		if(!$wpdb->get_row("SHOW INDEX FROM {$p}meet_classrooms WHERE Key_name='test_session_active'"))throw new \RuntimeException('God Mode migration verification failed: meet classroom test identity index');
		foreach(array(array('god_mode_authorisations','email_digest'),array('god_mode_audit_events','request_fingerprint_digest'),array('god_mode_participant_mappings','participant_digest'))as$shape){$row=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$shape[0]} LIKE '{$shape[1]}'");if(!$row||strtolower((string)$row->Type)!=='char(64)'||$row->Null!=='NO')throw new \RuntimeException('God Mode migration verification failed: digest shape '.$shape[0].'.'.$shape[1]);}
		if($wpdb->get_row("SHOW COLUMNS FROM {$p}god_mode_session_events LIKE 'updated_at'"))throw new \RuntimeException('God Mode migration verification failed: session events must be append-only');
		if($wpdb->get_row("SHOW COLUMNS FROM {$p}god_mode_audit_events LIKE 'updated_at'"))throw new \RuntimeException('God Mode migration verification failed: audit events must be append-only');
	}

	/**
	 * Schema 102 (migration 102): Google Meet recording retention, transcription and Mbox archive.
	 *
	 * Additive only. One processing row per verified artifact, append-only evidence events and
	 * append-only archive confirmations that must exist before an original Drive file is deleted.
	 */
	private static function install_meet_recording_retention(): void {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $p=$wpdb->prefix.'dzn_'; $c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}meet_recording_processing (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				artifact_id bigint unsigned NOT NULL,
				classroom_id bigint unsigned NOT NULL,
				lesson_id bigint unsigned NULL,
				state varchar(32) NOT NULL DEFAULT 'pending',
				attempt_count int unsigned NOT NULL DEFAULT 0,
				next_attempt_at datetime NULL,
				duration_ms bigint unsigned NULL,
				short_recording tinyint NOT NULL DEFAULT 0,
				privacy_verified_at datetime NULL,
				consent_eligible tinyint NOT NULL DEFAULT 0,
				consent_reason_code varchar(64) NULL,
				consent_snapshot_digest char(64) NULL,
				research_allowed tinyint NOT NULL DEFAULT 0,
				legal_hold_state varchar(16) NOT NULL DEFAULT 'clear',
				naming_state varchar(24) NOT NULL DEFAULT 'pending',
				instrument_id bigint unsigned NULL,
				instrument_uid char(26) NULL,
				instrument_name varchar(191) NULL,
				instrument_folder varchar(191) NULL,
				term_number int unsigned NULL,
				lesson_number int unsigned NULL,
				lesson_uid char(26) NULL,
				course_uid char(26) NULL,
				lesson_type varchar(32) NULL,
				canonical_title varchar(255) NULL,
				file_name varchar(255) NULL,
				rename_state varchar(24) NOT NULL DEFAULT 'pending',
				renamed_at datetime NULL,
				transcript_state varchar(24) NOT NULL DEFAULT 'pending',
				transcript_name varchar(255) NULL,
				transcript_json longtext NULL,
				transcript_sha256 char(64) NULL,
				transcript_object_key varchar(512) NULL,
				transcript_languages varchar(255) NULL,
				metadata_json longtext NULL,
				metadata_sha256 char(64) NULL,
				tags_json text NULL,
				search_index longtext NULL,
				metadata_object_key varchar(512) NULL,
				archive_object_key varchar(512) NULL,
				archive_manifest_key varchar(512) NULL,
				archive_node_identity varchar(191) NULL,
				source_bytes bigint unsigned NULL,
				source_sha256 char(64) NULL,
				destination_bytes bigint unsigned NULL,
				destination_sha256 char(64) NULL,
				upload_verified_at datetime NULL,
				deletion_state varchar(24) NOT NULL DEFAULT 'pending',
				deletion_reason_code varchar(64) NULL,
				source_deleted_at datetime NULL,
				failure_reason_code varchar(64) NULL,
				failure_detail varchar(255) NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY artifact_processing (artifact_id),
				KEY state_next (state,next_attempt_at),
				KEY classroom_processing (classroom_id),
				KEY instrument_processing (instrument_folder,id)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_recording_processing_events (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				artifact_id bigint unsigned NOT NULL,
				processing_id bigint unsigned NULL,
				event_code varchar(64) NOT NULL,
				state varchar(32) NOT NULL,
				detail_code varchar(64) NULL,
				detail_text varchar(255) NULL,
				source_sha256 char(64) NULL,
				destination_sha256 char(64) NULL,
				source_bytes bigint unsigned NULL,
				destination_bytes bigint unsigned NULL,
				occurred_at datetime NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				KEY artifact_event (artifact_id,id),
				KEY event_time (event_code,occurred_at)
			) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}meet_recording_archive_confirmations (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uid char(26) NOT NULL,
				processing_id bigint unsigned NOT NULL,
				artifact_id bigint unsigned NOT NULL,
				classroom_id bigint unsigned NOT NULL,
				object_key varchar(512) NOT NULL,
				manifest_key varchar(512) NULL,
				manifest_sha256 char(64) NULL,
				source_bytes bigint unsigned NOT NULL,
				source_sha256 char(64) NOT NULL,
				destination_bytes bigint unsigned NOT NULL,
				destination_sha256 char(64) NOT NULL,
				archive_node_identity varchar(191) NOT NULL,
				verified_at datetime NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uid (uid),
				UNIQUE KEY processing_confirmation (processing_id),
				KEY artifact_confirmation (artifact_id),
				KEY object_confirmation (object_key(191))
			) ENGINE=InnoDB $c",
		);
		foreach($tables as $sql) dbDelta(self::dbdelta_sql($sql));
		if($wpdb->last_error!=='') throw new \RuntimeException('Migration operation failed: meet recording retention');
	}

	private static function verify_meet_recording_retention_schema(): void {
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		$spec=array(
			'meet_recording_processing'=>array('uid','artifact_id','classroom_id','lesson_id','state','attempt_count','next_attempt_at','duration_ms','short_recording','privacy_verified_at','consent_eligible','consent_reason_code','consent_snapshot_digest','research_allowed','legal_hold_state','naming_state','instrument_id','instrument_uid','instrument_name','instrument_folder','term_number','lesson_number','lesson_uid','course_uid','lesson_type','canonical_title','file_name','rename_state','renamed_at','transcript_state','transcript_name','transcript_json','transcript_sha256','transcript_object_key','transcript_languages','metadata_json','metadata_sha256','tags_json','search_index','metadata_object_key','archive_object_key','archive_manifest_key','archive_node_identity','source_bytes','source_sha256','destination_bytes','destination_sha256','upload_verified_at','deletion_state','deletion_reason_code','source_deleted_at','failure_reason_code','failure_detail','created_at','updated_at'),
			'meet_recording_processing_events'=>array('uid','artifact_id','processing_id','event_code','state','detail_code','detail_text','source_sha256','destination_sha256','source_bytes','destination_bytes','occurred_at','created_at'),
			'meet_recording_archive_confirmations'=>array('uid','processing_id','artifact_id','classroom_id','object_key','manifest_key','manifest_sha256','source_bytes','source_sha256','destination_bytes','destination_sha256','archive_node_identity','verified_at','created_at'),
		);
		foreach($spec as $table=>$columns){
			$full=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$full))!==$full) throw new \RuntimeException('Migration verification failed: missing '.$table);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$full)),'InnoDB')!==0) throw new \RuntimeException('Migration verification failed: '.$table.' must use InnoDB');
			foreach($columns as $column) if(!$wpdb->get_row("SHOW COLUMNS FROM {$full} LIKE '{$column}'")) throw new \RuntimeException('Migration verification failed: missing '.$table.'.'.$column);
			foreach(array('access_token','refresh_token','client_secret','authorization_code','raw_payload','provider_payload') as $forbidden) if($wpdb->get_row("SHOW COLUMNS FROM {$full} LIKE '%{$forbidden}%'")) throw new \RuntimeException('Migration verification failed: Meet recording retention must not persist plaintext provider secrets: '.$table.'.'.$forbidden);
		}
		foreach(array('meet_recording_processing_events','meet_recording_archive_confirmations') as $table){
			foreach(array('updated_at','updated_by') as $mutable) if($wpdb->get_row("SHOW COLUMNS FROM {$p}{$table} LIKE '{$mutable}'")) throw new \RuntimeException('Migration verification failed: Meet recording evidence must be append-only: '.$table.'.'.$mutable);
		}
		foreach(array(
			array('meet_recording_processing','artifact_processing',true,array('artifact_id')),
			array('meet_recording_processing_events','uid',true,array('uid')),
			array('meet_recording_archive_confirmations','processing_confirmation',true,array('processing_id')),
		) as $index) if(!self::has_index_columns($p.$index[0],$index[1],$index[2],$index[3])) throw new \RuntimeException('Migration verification failed: Meet recording retention index '.$index[1]);
		foreach(array(
			array('meet_recording_processing','consent_snapshot_digest'),array('meet_recording_processing','transcript_sha256'),array('meet_recording_processing','metadata_sha256'),array('meet_recording_processing','source_sha256'),array('meet_recording_processing','destination_sha256'),
			array('meet_recording_processing_events','source_sha256'),array('meet_recording_processing_events','destination_sha256'),
			array('meet_recording_archive_confirmations','manifest_sha256'),array('meet_recording_archive_confirmations','source_sha256'),array('meet_recording_archive_confirmations','destination_sha256'),
		) as $digest){
			$column=$wpdb->get_row("SHOW COLUMNS FROM {$p}{$digest[0]} LIKE '{$digest[1]}'");
			if(!$column||strtolower((string)$column->Type)!=='char(64)') throw new \RuntimeException('Migration verification failed: digest column '.$digest[0].'.'.$digest[1]);
		}
	}

	/**
	 * Canonical attendance correction authority (Schema 67 / migration 104).
	 *
	 * Additive only: records the controlled cancellation cause beside the append-only delivery
	 * outcome and its digest-only command evidence. No existing row is rewritten or backfilled.
	 */
	private static function install_canonical_attendance_correction_authority():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array('canonical_lesson_delivery_outcomes','canonical_lesson_delivery_commands') as $table){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration operation failed: missing '.$table);
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'cause_code'")){
				if($wpdb->query("ALTER TABLE {$physical} ADD COLUMN cause_code varchar(32) NULL")===false)throw new \RuntimeException('Migration operation failed: add '.$table.'.cause_code');
			}
		}
	}

	private static function verify_canonical_attendance_correction_authority_schema():void{
		global $wpdb; $p=$wpdb->prefix.'dzn_';
		foreach(array('canonical_lesson_delivery_outcomes','canonical_lesson_delivery_commands') as $table){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);
			$column=$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'cause_code'");
			if(!$column||strtolower((string)$column->Type)!=='varchar(32)'||$column->Null!=='YES')throw new \RuntimeException('Migration verification failed: attendance correction cause column '.$table);
			if($wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: delivery evidence must stay immutable');
		}
	}


	/**
	 * ORP-FIN-016 / ORP-REM-058: Student+Teacher (+Course) remuneration agreements (Schema 68 / migration 105).
	 *
	 * Additive only: three append-only/effective-dated agreement tables and nullable provenance columns on
	 * the immutable golden-hour detail table. Historical snapshot/detail amounts are never rewritten.
	 */
	private static function install_remuneration_agreements():void{
		global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}finance_remuneration_agreements (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,scope_kind varchar(32) NOT NULL,course_scope_id bigint unsigned NOT NULL DEFAULT 0,base_rate_amount_minor bigint unsigned NULL,base_rate_currency char(3) NULL,golden_hour_treatment varchar(16) NOT NULL DEFAULT 'inherit',golden_hour_basis_points int unsigned NULL,effective_from datetime NOT NULL,effective_until datetime NULL,status varchar(16) NOT NULL,reason_code varchar(64) NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,agreement_version int unsigned NOT NULL,active_slot tinyint unsigned NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,updated_at datetime NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY reference_code(reference_code),UNIQUE KEY scope_version(student_id,teacher_id,scope_kind,course_scope_id,agreement_version),UNIQUE KEY agreement_scope_slot(student_id,teacher_id,scope_kind,course_scope_id,active_slot),KEY student_teacher(student_id,teacher_id),KEY teacher_status(teacher_id,status),KEY course_scope(course_scope_id),KEY effective(effective_from,effective_until)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_remuneration_agreement_events (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,agreement_id bigint unsigned NOT NULL,event_sequence int unsigned NOT NULL,event_type varchar(16) NOT NULL,from_status varchar(16) NULL,to_status varchar(16) NOT NULL,effective_until datetime NULL,reason_code varchar(64) NULL,evidence_channel varchar(32) NULL,evidence_reference_digest char(64) NULL,evidence_at datetime NULL,occurred_at datetime NOT NULL,recorded_at datetime NOT NULL,recorded_by bigint unsigned NOT NULL DEFAULT 0,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY agreement_sequence(agreement_id,event_sequence),KEY agreement_event(agreement_id,event_type)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_remuneration_agreement_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,command_domain varchar(24) NOT NULL,operation varchar(32) NOT NULL,command_key_digest char(64) NOT NULL,command_payload_digest char(64) NOT NULL,student_id bigint unsigned NOT NULL,teacher_id bigint unsigned NOT NULL,agreement_id bigint unsigned NULL,scope_kind varchar(32) NOT NULL,course_scope_id bigint unsigned NOT NULL DEFAULT 0,result_state varchar(24) NOT NULL,result_agreement_id bigint unsigned NULL,reason_code varchar(64) NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY command_key_digest(command_key_digest),KEY agreement_id(agreement_id),KEY teacher_id(teacher_id)) ENGINE=InnoDB $c"
		);
		foreach($tables as$sql)dbDelta(self::dbdelta_sql($sql));
		if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: remuneration agreements '.$wpdb->last_error);
		$detail=$p.'finance_golden_hour_details';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$detail))!==$detail)throw new \RuntimeException('Migration operation failed: missing finance_golden_hour_details');
		$columns=array(
			'agreement_id'=>"bigint unsigned NULL AFTER review_reason",
			'agreement_version'=>"int unsigned NOT NULL DEFAULT 0 AFTER agreement_id",
			'agreement_base_rate_amount_minor'=>"bigint unsigned NULL AFTER agreement_version",
			'agreement_golden_hour_treatment'=>"varchar(16) NULL AFTER agreement_base_rate_amount_minor",
			'agreement_golden_hour_basis_points'=>"int unsigned NULL AFTER agreement_golden_hour_treatment",
		);
		foreach($columns as$name=>$definition){
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$detail} LIKE '{$name}'")){
				if($wpdb->query("ALTER TABLE {$detail} ADD COLUMN {$name} {$definition}")===false)throw new \RuntimeException('Migration operation failed: add finance_golden_hour_details.'.$name);
			}
		}
		foreach(array('finance_remuneration_agreements','finance_remuneration_agreement_events','finance_remuneration_agreement_commands') as$table){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration operation failed: missing '.$table);
		}
	}

	private static function verify_remuneration_agreements_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$expected=array(
			'finance_remuneration_agreements'=>array('id','uid','student_id','teacher_id','scope_kind','course_scope_id','base_rate_amount_minor','base_rate_currency','golden_hour_treatment','golden_hour_basis_points','effective_from','effective_until','status','reason_code','evidence_channel','evidence_reference_digest','evidence_at','agreement_version','active_slot','recorded_at','recorded_by','created_at','created_by','updated_at'),
			'finance_remuneration_agreement_events'=>array('id','uid','agreement_id','event_sequence','event_type','from_status','to_status','effective_until','reason_code','evidence_channel','evidence_reference_digest','evidence_at','occurred_at','recorded_at','recorded_by','created_at','created_by'),
			'finance_remuneration_agreement_commands'=>array('id','command_domain','operation','command_key_digest','command_payload_digest','student_id','teacher_id','agreement_id','scope_kind','course_scope_id','result_state','result_agreement_id','reason_code','created_at','created_by'),
		);
		foreach($expected as$table=>$columns){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: '.$table.' must be InnoDB');
			foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: '.$table.'.'.$column);
			if($table!=='finance_remuneration_agreements'&&$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: '.$table.' must stay immutable');
		}
		if(!self::has_index_columns($p.'finance_remuneration_agreements','agreement_scope_slot',true,array('student_id','teacher_id','scope_kind','course_scope_id','active_slot')))throw new \RuntimeException('Migration verification failed: remuneration agreement live scope unique index');
		if(!self::has_index_columns($p.'finance_remuneration_agreement_commands','command_key_digest',true,array('command_key_digest')))throw new \RuntimeException('Migration verification failed: remuneration agreement command key unique index');
		$detail=$p.'finance_golden_hour_details';
		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$detail))!==$detail)throw new \RuntimeException('Migration verification failed: missing finance_golden_hour_details');
		$golden=array('agreement_id'=>'bigint unsigned','agreement_version'=>'int unsigned','agreement_base_rate_amount_minor'=>'bigint unsigned','agreement_golden_hour_treatment'=>'varchar(16)','agreement_golden_hour_basis_points'=>'int unsigned');
		foreach($golden as$column=>$type){
			$row=$wpdb->get_row("SHOW COLUMNS FROM {$detail} LIKE '{$column}'");
			$actual=strtolower(preg_replace('/\(\d+\)/','',(string)($row->Type??'')));
			$expected=preg_replace('/\(\d+\)/','',$type);
			if(!$row||$actual!==$expected)throw new \RuntimeException('Migration verification failed: golden-hour agreement provenance '.$column);
			if($column==='agreement_version'){if($row->Null!=='NO')throw new \RuntimeException('Migration verification failed: agreement_version must be NOT NULL');}
			elseif($row->Null!=='YES')throw new \RuntimeException('Migration verification failed: '.$column.' must be nullable');
		}
		$invalid=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}finance_remuneration_agreements WHERE student_id<1 OR teacher_id<1 OR (scope_kind='student_teacher' AND course_scope_id<>0) OR (scope_kind='student_teacher_course' AND course_scope_id<1) OR scope_kind NOT IN ('student_teacher','student_teacher_course')");
		if($invalid!==0)throw new \RuntimeException('Migration verification failed: remuneration agreement scope must be Student+Teacher (+Course)');
	}



	/**
	 * FIN-014 / ORP-REM-056: statement lifecycle authority (Schema 69 / migration 106).
	 *
	 * Additive only: immutable statement version snapshots, immutable event-to-cashbook links, and
	 * safe event attribution columns. Historical statement lines, events and prior payable totals are
	 * never rewritten; existing issued/paid historical statements receive one version snapshot and
	 * existing TOM payment events with a legacy cashbook source link receive that durable event link.
	 */
	private static function install_statement_lifecycle_authority():void{
		global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$p=$wpdb->prefix.'dzn_';$c=$wpdb->get_charset_collate();
		$tables=array(
			"CREATE TABLE {$p}finance_statement_versions (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,statement_id bigint unsigned NOT NULL,version_number int unsigned NOT NULL,state varchar(16) NOT NULL,currency char(3) NOT NULL,payable_amount_minor bigint unsigned NOT NULL,adjustments_net_minor bigint NOT NULL DEFAULT 0,net_paid_minor bigint unsigned NOT NULL DEFAULT 0,effective_payable_minor bigint unsigned NOT NULL,outstanding_minor bigint unsigned NOT NULL,credit_minor bigint unsigned NOT NULL DEFAULT 0,line_count int unsigned NOT NULL,lines_digest char(64) NOT NULL,derivation_digest char(64) NOT NULL,source_version_id bigint unsigned NULL,event_id bigint unsigned NOT NULL,issued_at datetime NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,version_digest char(64) NOT NULL,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY statement_version(statement_id,version_number),KEY statement_id(statement_id),KEY source_version(source_version_id),KEY event_id(event_id)) ENGINE=InnoDB $c",
			"CREATE TABLE {$p}finance_statement_event_cash_links (id bigint unsigned NOT NULL AUTO_INCREMENT,uid char(26) NOT NULL,statement_id bigint unsigned NOT NULL,event_id bigint unsigned NOT NULL,event_type varchar(24) NOT NULL,cash_transaction_id bigint unsigned NOT NULL,source_uid varchar(191) NOT NULL,leg varchar(16) NOT NULL,amount_minor bigint unsigned NOT NULL,currency char(3) NOT NULL,created_at datetime NOT NULL,created_by bigint unsigned NOT NULL DEFAULT 0,PRIMARY KEY(id),UNIQUE KEY uid(uid),UNIQUE KEY event_id(event_id),UNIQUE KEY source_uid(source_uid),KEY statement_id(statement_id),KEY cash_transaction_id(cash_transaction_id)) ENGINE=InnoDB $c",
		);
		foreach($tables as$sql)dbDelta(self::dbdelta_sql($sql));
		if($wpdb->last_error!=='')throw new \RuntimeException('Migration operation failed: statement lifecycle tables '.$wpdb->last_error);
		$events=$p.'finance_statement_events';
		$columns=array(
			'event_uid'=>"char(26) NULL AFTER id",
			'command_key_digest'=>"char(64) NULL AFTER event_uid",
			'adjustment_type'=>"varchar(16) NULL AFTER command_key_digest",
			'adjustment_effective_date'=>"date NULL AFTER adjustment_type",
			'reference_label'=>"varchar(191) NULL AFTER adjustment_effective_date",
		);
		foreach($columns as$name=>$definition){
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE '{$name}'")){
				if($wpdb->query("ALTER TABLE {$events} ADD COLUMN {$name} {$definition}")===false)throw new \RuntimeException('Migration operation failed: add finance_statement_events.'.$name);
			}
		}
		$indexes=array(
			array('event_uid',"ALTER TABLE {$events} ADD UNIQUE KEY event_uid (event_uid)"),
			array('command_key_digest_unique',"ALTER TABLE {$events} ADD UNIQUE KEY command_key_digest_unique (command_key_digest)"),
			array('reverses_event_unique',"ALTER TABLE {$events} ADD UNIQUE KEY reverses_event_unique (reverses_event_id)"),
			array('statement_event_type',"ALTER TABLE {$events} ADD KEY statement_event_type (statement_id,event_type)"),
		);
		foreach($indexes as$index){
			if(!$db_index=$wpdb->get_row($wpdb->prepare("SHOW INDEX FROM {$events} WHERE Key_name=%s",$index[0]))){
				if($wpdb->query($index[1])===false)throw new \RuntimeException('Migration operation failed: statement event index '.$index[0].' '.$wpdb->last_error);
			}
		}
		// Backfill one immutable version snapshot for historical issued statements created before FIN-014.
		$statements=$wpdb->get_results("SELECT statement.* FROM {$p}finance_statements statement WHERE statement.state IN ('issued','paid','reversed','superseded') AND NOT EXISTS (SELECT 1 FROM {$p}finance_statement_versions version WHERE version.statement_id=statement.id) ORDER BY statement.id");
		foreach((array)$statements as$statement){
			$events_rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}finance_statement_events WHERE statement_id=%d ORDER BY event_sequence,id",(int)$statement->id));
			$events_rows=is_array($events_rows)?$events_rows:array();
			$issuedEvent=null;
			foreach($events_rows as$eventRow)if((string)$eventRow->event_type==='issued'){$issuedEvent=$eventRow;break;}
			if(!$issuedEvent)throw new \RuntimeException('Migration operation failed: issued statement has no issuance event: '.(int)$statement->id);
			$balances=\Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementLedger::balances($statement,$events_rows);
			$values=array(
				'uid'=>\Delnavazan\Platform\Core\Support\Identifier::uid(),'statement_id'=>(int)$statement->id,'version_number'=>1,
				'state'=>(string)$statement->state,'currency'=>(string)$statement->currency,
				'payable_amount_minor'=>(int)$balances['payable_amount_minor'],'adjustments_net_minor'=>(int)$balances['adjustments_net_minor'],
				'net_paid_minor'=>(int)$balances['net_paid_minor'],'effective_payable_minor'=>(int)$balances['effective_payable_minor'],
				'outstanding_minor'=>(int)$balances['outstanding_minor'],'credit_minor'=>(int)$balances['credit_minor'],
				'line_count'=>(int)$statement->total_line_count,'lines_digest'=>(string)$statement->derivation_digest,
				'derivation_digest'=>(string)$statement->derivation_digest,'source_version_id'=>null,
				'event_id'=>(int)$issuedEvent->id,'issued_at'=>$statement->issued_at===null?null:(string)$statement->issued_at,
				'created_at'=>(string)$statement->created_at,'created_by'=>(int)$statement->created_by,
			);
			$values['version_digest']=\Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementLedger::versionDigest($values);
			if($wpdb->insert($p.'finance_statement_versions',$values)===false)throw new \RuntimeException('Migration operation failed: statement version backfill '.$wpdb->last_error);
		}
		// Link historical TOM payment events to their legacy statement-level cashbook source when it matches.
		$legacyPayments=$wpdb->get_results("SELECT event.*,statement.currency statement_currency,statement.payable_amount_minor statement_payable FROM {$p}finance_statement_events event INNER JOIN {$p}finance_statements statement ON statement.id=event.statement_id WHERE event.event_type='payment_recorded' AND event.event_uid IS NULL AND statement.currency='TOM' AND NOT EXISTS (SELECT 1 FROM {$p}finance_statement_event_cash_links link WHERE link.event_id=event.id) ORDER BY event.id");
		foreach((array)$legacyPayments as$paymentEvent){
			$legacy=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_cash_source_links WHERE source_domain='teacher_statement' AND source_uid=%s AND leg='payment'",'statement:'.(int)$paymentEvent->statement_id));
			if(!$legacy)continue;
			$tx=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_cash_transactions WHERE id=%d",(int)$legacy->transaction_id));
			if(!$tx||(string)$tx->account_key!=='iran'||(string)$tx->currency!=='TOM'||(string)$tx->transaction_kind!=='expense')continue;
			$amount=$paymentEvent->amount_minor!==null?(int)$paymentEvent->amount_minor:(int)$paymentEvent->statement_payable;
			if($amount<1||$amount!==(int)$tx->amount_minor)continue;
			$link=array(
				'uid'=>\Delnavazan\Platform\Core\Support\Identifier::uid(),'statement_id'=>(int)$paymentEvent->statement_id,'event_id'=>(int)$paymentEvent->id,
				'event_type'=>'payment_recorded','cash_transaction_id'=>(int)$tx->id,'source_uid'=>'teacher_statement_payment:legacy-event:'.(int)$paymentEvent->id,
				'leg'=>'payment','amount_minor'=>$amount,'currency'=>'TOM','created_at'=>gmdate('Y-m-d H:i:s'),'created_by'=>0,
			);
			if($wpdb->insert($p.'finance_statement_event_cash_links',$link)===false)throw new \RuntimeException('Migration operation failed: legacy payment cash link '.$wpdb->last_error);
		}
	}

	private static function verify_statement_lifecycle_authority_schema():void{
		global $wpdb;$p=$wpdb->prefix.'dzn_';
		$expected=array(
			'finance_statement_versions'=>array('id','uid','statement_id','version_number','state','currency','payable_amount_minor','adjustments_net_minor','net_paid_minor','effective_payable_minor','outstanding_minor','credit_minor','line_count','lines_digest','derivation_digest','source_version_id','event_id','issued_at','created_at','created_by','version_digest'),
			'finance_statement_event_cash_links'=>array('id','uid','statement_id','event_id','event_type','cash_transaction_id','source_uid','leg','amount_minor','currency','created_at','created_by'),
		);
		foreach($expected as$table=>$columns){
			$physical=$p.$table;
			if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$physical))!==$physical)throw new \RuntimeException('Migration verification failed: missing '.$table);
			if(strcasecmp((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$physical)),'InnoDB')!==0)throw new \RuntimeException('Migration verification failed: '.$table.' must be InnoDB');
			foreach($columns as$column)if(!$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: '.$table.'.'.$column);
			if($wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE 'updated_at'"))throw new \RuntimeException('Migration verification failed: '.$table.' must stay immutable');
		}
		if(!self::has_index_columns($p.'finance_statement_versions','statement_version',true,array('statement_id','version_number')))throw new \RuntimeException('Migration verification failed: statement version sequence uniqueness');
		if(!self::has_index_columns($p.'finance_statement_event_cash_links','event_id',true,array('event_id')))throw new \RuntimeException('Migration verification failed: statement event cash link uniqueness');
		if(!self::has_index_columns($p.'finance_statement_event_cash_links','source_uid',true,array('source_uid')))throw new \RuntimeException('Migration verification failed: statement event source identity uniqueness');
		$events=$p.'finance_statement_events';
		foreach(array('event_uid','command_key_digest','adjustment_type','adjustment_effective_date','reference_label') as$column){
			if(!$wpdb->get_row("SHOW COLUMNS FROM {$events} LIKE '{$column}'"))throw new \RuntimeException('Migration verification failed: finance_statement_events.'.$column);
		}
		foreach(array(array('event_uid',true,array('event_uid')),array('command_key_digest_unique',true,array('command_key_digest')),array('reverses_event_unique',true,array('reverses_event_id')),array('statement_event_type',false,array('statement_id','event_type'))) as$index){
			if(!self::has_index_columns($events,$index[0],$index[1],$index[2]))throw new \RuntimeException('Migration verification failed: statement event index '.$index[0]);
		}
		foreach((array)$wpdb->get_results("SELECT * FROM {$p}finance_statement_versions ORDER BY statement_id,version_number,id") as$version){
			$values=get_object_vars($version);
			if(!\Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementLedger::versionDigestMatches($values))throw new \RuntimeException('Migration verification failed: statement version digest '.$version->id);
			if(!in_array((string)$version->state,array('draft','issued','paid','reversed','superseded','withdrawn'),true))throw new \RuntimeException('Migration verification failed: statement version state '.$version->id);
			if((int)$version->statement_id<1||!$wpdb->get_row($wpdb->prepare("SELECT id FROM {$p}finance_statements WHERE id=%d",(int)$version->statement_id)))throw new \RuntimeException('Migration verification failed: statement version parent '.$version->id);
			if($version->source_version_id!==null&&!$wpdb->get_row($wpdb->prepare("SELECT id FROM {$p}finance_statement_versions WHERE id=%d",(int)$version->source_version_id)))throw new \RuntimeException('Migration verification failed: statement version source '.$version->id);
			if(!$wpdb->get_row($wpdb->prepare("SELECT id FROM {$events} WHERE id=%d AND statement_id=%d",(int)$version->event_id,(int)$version->statement_id)))throw new \RuntimeException('Migration verification failed: statement version event '.$version->id);
		}
		$missing=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}finance_statements statement WHERE statement.state IN ('issued','paid','reversed','superseded') AND NOT EXISTS (SELECT 1 FROM {$p}finance_statement_versions version WHERE version.statement_id=statement.id AND version.version_number=1)");
		if($missing!==0)throw new \RuntimeException('Migration verification failed: issued statement missing immutable version snapshot');
		$badEvents=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$events} WHERE (event_type='adjustment_recorded' AND (adjustment_type IS NULL OR adjustment_type NOT IN ('debit','credit') OR adjustment_effective_date IS NULL)) OR (event_type IN ('payment_recorded','payment_reversed') AND event_uid IS NOT NULL AND (currency IS NULL OR amount_minor IS NULL OR amount_minor<1))");
		if($badEvents!==0)throw new \RuntimeException('Migration verification failed: invalid statement lifecycle event shape');
		$missingLinks=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$events} event LEFT JOIN {$p}finance_statement_event_cash_links link ON link.event_id=event.id WHERE event.event_type IN ('payment_recorded','payment_reversed') AND event.event_uid IS NOT NULL AND link.id IS NULL");
		if($missingLinks!==0)throw new \RuntimeException('Migration verification failed: statement payment or reversal event missing cashbook link');
		foreach((array)$wpdb->get_results("SELECT link.*,link.event_type link_event_type,event.statement_id event_statement_id,event.event_type event_type,event.event_uid event_uid,event.amount_minor event_amount,event.currency event_currency,statement.payable_amount_minor statement_payable,tx.account_key tx_account,tx.currency tx_currency,tx.transaction_kind tx_kind,tx.amount_minor tx_amount,tx.direction tx_direction,tx.reverses_transaction_id tx_reverses FROM {$p}finance_statement_event_cash_links link LEFT JOIN {$events} event ON event.id=link.event_id LEFT JOIN {$p}finance_statements statement ON statement.id=event.statement_id LEFT JOIN {$p}finance_cash_transactions tx ON tx.id=link.cash_transaction_id") as$link){
			if($link->event_type===null||$link->tx_kind===null)throw new \RuntimeException('Migration verification failed: statement cash link references missing event or transaction');
			if((int)$link->event_statement_id!==(int)$link->statement_id||(string)$link->link_event_type!==(string)$link->event_type)throw new \RuntimeException('Migration verification failed: statement cash link scope');
			if($link->tx_account!=='iran'||$link->tx_currency!=='TOM'||$link->currency!=='TOM')throw new \RuntimeException('Migration verification failed: statement cash link must be Iran TOM');
			$expectedAmount=$link->event_amount!==null?(int)$link->event_amount:(int)$link->statement_payable;
			if($link->event_amount===null&&$link->event_uid!==null)throw new \RuntimeException('Migration verification failed: statement cash link legacy null amount must belong to a legacy event');
			if((int)$link->amount_minor!==(int)$link->tx_amount||$expectedAmount!==(int)$link->tx_amount)throw new \RuntimeException('Migration verification failed: statement cash link amount mismatch');
			if($link->event_amount!==null&&(string)$link->event_currency!=='TOM')throw new \RuntimeException('Migration verification failed: statement cash link event currency mismatch');
			if($link->event_amount===null&&$link->event_currency!==null&&(string)$link->event_currency!=='TOM')throw new \RuntimeException('Migration verification failed: statement cash link legacy event currency mismatch');
			if($link->event_type==='payment_recorded'&&((string)$link->tx_kind!=='expense'||(int)$link->tx_direction!==-1||(string)$link->leg!=='payment'))throw new \RuntimeException('Migration verification failed: statement payment cash link shape');
			if($link->event_type==='payment_reversed'&&((string)$link->tx_kind!=='reversal'||(int)$link->tx_direction!==1||(string)$link->leg!=='reversal'||$link->tx_reverses===null))throw new \RuntimeException('Migration verification failed: statement reversal cash link shape');
		}
		if($wpdb->get_var("SELECT COUNT(*) FROM {$events} reversal LEFT JOIN {$events} payment ON payment.id=reversal.reverses_event_id AND payment.statement_id=reversal.statement_id AND payment.event_type='payment_recorded' WHERE reversal.event_type='payment_reversed' AND reversal.event_uid IS NOT NULL AND payment.id IS NULL")>0)throw new \RuntimeException('Migration verification failed: statement reversal must reference a payment event of the same statement');
	}
}
