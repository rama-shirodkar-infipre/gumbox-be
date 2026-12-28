-- Derived from Gumbox_Database_Schema.sql, excluding tables in earlier Laravel migrations.

CREATE TABLE vendors (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(26) NOT NULL,
  business_name VARCHAR(90) NOT NULL,
  owner_name VARCHAR(80) NOT NULL,
  business_email VARCHAR(254) NOT NULL,
  mobile_e164 VARCHAR(16) NOT NULL,
  vendor_type ENUM('PROFESSIONAL','AGENCY') NOT NULL,
  legal_entity ENUM('INDIVIDUAL','PROPRIETORSHIP','PARTNERSHIP','COMPANY') NOT NULL,
  primary_area_id BIGINT UNSIGNED NOT NULL,
  operating_address VARCHAR(140) NOT NULL,
  operating_pin CHAR(6) NOT NULL,
  experience_years TINYINT UNSIGNED NOT NULL,
  team_size SMALLINT UNSIGNED NOT NULL,
  description VARCHAR(220) NOT NULL,
  languages VARCHAR(80) NOT NULL,
  registration_no VARCHAR(40) NULL,
  trade_licence_no VARCHAR(40) NULL,
  website VARCHAR(120) NULL,
  pan_ciphertext VARBINARY(1024) NULL,
  gstin_ciphertext VARBINARY(1024) NULL,
  preferred_tier ENUM('REGULAR','PREMIUM') NOT NULL,
  review_status ENUM('DRAFT','PENDING','CHANGES_REQUESTED','APPROVED','SUSPENDED') NOT NULL DEFAULT 'DRAFT',
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  is_online BOOLEAN NOT NULL DEFAULT FALSE,
  application_version INT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  CONSTRAINT uq_vendor_public UNIQUE (public_id),
  CONSTRAINT uq_vendor_email UNIQUE (business_email),
  CONSTRAINT fk_vendor_primary_area FOREIGN KEY (primary_area_id) REFERENCES service_areas (id),
  CONSTRAINT ck_vendor_experience CHECK (experience_years <= 70),
  CONSTRAINT ck_vendor_team CHECK (team_size BETWEEN 1 AND 500)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_members (
  vendor_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  member_role ENUM('OWNER','MANAGER','TECHNICIAN') NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  PRIMARY KEY (vendor_id, user_id),
  CONSTRAINT fk_vm_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_vm_user FOREIGN KEY (user_id) REFERENCES users (id),
  KEY ix_vm_user_lookup (user_id, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_payout_accounts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  vendor_id BIGINT UNSIGNED NOT NULL,
  provider ENUM('MOCK','CASHFREE','RAZORPAY') NOT NULL,
  account_holder VARCHAR(90) NOT NULL,
  bank_name VARCHAR(80) NOT NULL,
  account_last4 CHAR(4) NOT NULL,
  ifsc CHAR(11) NOT NULL,
  beneficiary_ref VARCHAR(128) COLLATE utf8mb4_bin NULL,
  status ENUM('PENDING','VERIFIED','DISABLED') NOT NULL DEFAULT 'PENDING',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_vpa_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT uq_vpa_provider_beneficiary UNIQUE (provider, beneficiary_ref),
  KEY ix_vpa_vendor_active (vendor_id, provider, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_documents (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  vendor_id BIGINT UNSIGNED NOT NULL,
  application_version INT UNSIGNED NOT NULL,
  kind ENUM('IDENTITY','PAN','ADDRESS','BANK','REGISTRATION','GST','LICENCE') NOT NULL,
  object_key VARCHAR(512) COLLATE utf8mb4_bin NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  mime_type VARCHAR(80) NOT NULL,
  byte_size INT UNSIGNED NOT NULL,
  scan_status ENUM('PENDING','CLEAN','REJECTED','DEMO') NOT NULL,
  uploaded_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_doc_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_doc_user FOREIGN KEY (uploaded_by) REFERENCES users (id),
  CONSTRAINT uq_doc_version_type UNIQUE (vendor_id, application_version, kind),
  CONSTRAINT uq_doc_object UNIQUE (object_key),
  CONSTRAINT ck_doc_size CHECK (byte_size BETWEEN 1 AND 2097152)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_reviews (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  vendor_id BIGINT UNSIGNED NOT NULL,
  application_version INT UNSIGNED NOT NULL,
  actor_user_id BIGINT UNSIGNED NOT NULL,
  decision ENUM('SUBMITTED','CHANGES_REQUESTED','APPROVED','SUSPENDED','REINSTATED') NOT NULL,
  reason VARCHAR(500) NULL,
  checklist_json JSON NOT NULL,
  application_snapshot_json JSON NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_review_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_review_actor FOREIGN KEY (actor_user_id) REFERENCES users (id),
  KEY ix_review_timeline (vendor_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_coverage (
  vendor_id BIGINT UNSIGNED NOT NULL,
  area_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (vendor_id, area_id),
  CONSTRAINT fk_vc_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_vc_area FOREIGN KEY (area_id) REFERENCES service_areas (id),
  KEY ix_vc_match (area_id, vendor_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_services (
  vendor_id BIGINT UNSIGNED NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  PRIMARY KEY (vendor_id, service_id),
  CONSTRAINT fk_vs_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_vs_service FOREIGN KEY (service_id) REFERENCES services (id),
  KEY ix_vs_matching (service_id, is_active, vendor_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_rate_requests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  vendor_id BIGINT UNSIGNED NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  city_id BIGINT UNSIGNED NOT NULL,
  regular_minor INT UNSIGNED NOT NULL,
  premium_minor INT UNSIGNED NOT NULL,
  status ENUM('PENDING','APPROVED','REJECTED','SUPERSEDED') NOT NULL DEFAULT 'PENDING',
  reason VARCHAR(300) NULL,
  submitted_by BIGINT UNSIGNED NOT NULL,
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_vr_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_vr_service FOREIGN KEY (service_id) REFERENCES services (id),
  CONSTRAINT fk_vr_city FOREIGN KEY (city_id) REFERENCES cities (id),
  CONSTRAINT fk_vr_submit FOREIGN KEY (submitted_by) REFERENCES users (id),
  CONSTRAINT fk_vr_review FOREIGN KEY (reviewed_by) REFERENCES users (id),
  CONSTRAINT ck_vr_amount CHECK (regular_minor BETWEEN 100 AND 10000000 AND premium_minor BETWEEN regular_minor AND 10000000),
  KEY ix_vr_rates (vendor_id, service_id, city_id, status, reviewed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_resources (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  vendor_id BIGINT UNSIGNED NOT NULL,
  technician_user_id BIGINT UNSIGNED NULL,
  name VARCHAR(80) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  CONSTRAINT fk_resource_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_resource_tech FOREIGN KEY (technician_user_id) REFERENCES users (id),
  KEY ix_resource_match (vendor_id, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_hours (
  vendor_id BIGINT UNSIGNED NOT NULL,
  iso_weekday TINYINT UNSIGNED NOT NULL,
  start_local TIME NOT NULL,
  end_local TIME NOT NULL,
  allow_immediate BOOLEAN NOT NULL DEFAULT TRUE,
  PRIMARY KEY (vendor_id, iso_weekday),
  CONSTRAINT fk_hours_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT ck_hours_window CHECK (iso_weekday BETWEEN 1 AND 7 AND start_local < end_local)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE vendor_blackouts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  vendor_id BIGINT UNSIGNED NOT NULL,
  resource_id BIGINT UNSIGNED NULL,
  start_at DATETIME(6) NOT NULL,
  end_at DATETIME(6) NOT NULL,
  reason VARCHAR(140) NULL,
  CONSTRAINT fk_blackout_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_blackout_resource FOREIGN KEY (resource_id) REFERENCES vendor_resources (id),
  CONSTRAINT ck_blackout_interval CHECK (start_at < end_at),
  KEY ix_blackout_lookup (vendor_id, start_at, end_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE plan_prices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  plan_code VARCHAR(24) NOT NULL,
  term_months TINYINT UNSIGNED NOT NULL,
  amount_minor INT UNSIGNED NOT NULL,
  discount_minor INT UNSIGNED NOT NULL DEFAULT 0,
  effective_from DATETIME(6) NOT NULL,
  is_enabled BOOLEAN NOT NULL DEFAULT TRUE,
  created_by BIGINT UNSIGNED NULL,
  CONSTRAINT uq_plan_version UNIQUE (plan_code, term_months, effective_from),
  CONSTRAINT fk_plan_creator FOREIGN KEY (created_by) REFERENCES users (id),
  CONSTRAINT ck_plan_options CHECK ((plan_code = 'CUSTOMER_FREE' AND term_months = 0 AND amount_minor = 0 AND discount_minor = 0)
OR (plan_code = 'CUSTOMER_PLUS' AND term_months IN (1,12) AND amount_minor > 0)
OR (plan_code IN ('PRO_REGULAR','PRO_PREMIUM','AGENCY_REGULAR','AGENCY_PREMIUM')
AND term_months IN (1,3,12) AND amount_minor > 0 AND discount_minor = 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE payment_policies (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  city_id BIGINT UNSIGNED NOT NULL,
  collection_mode ENUM('PLATFORM','DIRECT') NOT NULL,
  commission_bps SMALLINT UNSIGNED NOT NULL,
  effective_from DATETIME(6) NOT NULL,
  updated_by BIGINT UNSIGNED NULL,
  CONSTRAINT fk_policy_city FOREIGN KEY (city_id) REFERENCES cities (id),
  CONSTRAINT fk_policy_actor FOREIGN KEY (updated_by) REFERENCES users (id),
  CONSTRAINT uq_policy_version UNIQUE (city_id, effective_from),
  CONSTRAINT ck_policy_commission CHECK (commission_bps <= 10000 AND (collection_mode <> 'DIRECT' OR commission_bps = 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE bookings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(26) NOT NULL,
  booking_code VARCHAR(28) NOT NULL,
  customer_user_id BIGINT UNSIGNED NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  area_id BIGINT UNSIGNED NOT NULL,
  vendor_id BIGINT UNSIGNED NULL,
  resource_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  status ENUM('UNMATCHED','CONFIRMED','EN_ROUTE','IN_PROGRESS','COMPLETED','CANCELLED','NO_SHOW') NOT NULL,
  mode ENUM('NOW','LATER') NOT NULL,
  tier ENUM('REGULAR','PREMIUM') NOT NULL,
  scheduled_start_at DATETIME(6) NULL,
  occupied_until DATETIME(6) NULL,
  duration_minutes SMALLINT UNSIGNED NOT NULL,
  buffer_minutes SMALLINT UNSIGNED NOT NULL,
  address_snapshot JSON NOT NULL,
  service_snapshot JSON NOT NULL,
  policy_id BIGINT UNSIGNED NOT NULL,
  collection_mode ENUM('PLATFORM','DIRECT') NOT NULL,
  commission_bps SMALLINT UNSIGNED NOT NULL,
  base_minor INT UNSIGNED NOT NULL,
  discount_minor INT UNSIGNED NOT NULL DEFAULT 0,
  quote_minor INT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'INR',
  version INT UNSIGNED NOT NULL DEFAULT 1,
  completed_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  CONSTRAINT uq_book_public UNIQUE (public_id),
  CONSTRAINT uq_book_code UNIQUE (booking_code),
  CONSTRAINT fk_book_customer FOREIGN KEY (customer_user_id) REFERENCES customer_profiles (user_id),
  CONSTRAINT fk_book_service FOREIGN KEY (service_id) REFERENCES services (id),
  CONSTRAINT fk_book_area FOREIGN KEY (area_id) REFERENCES service_areas (id),
  CONSTRAINT fk_book_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_book_resource FOREIGN KEY (resource_id) REFERENCES vendor_resources (id),
  CONSTRAINT fk_book_creator FOREIGN KEY (created_by) REFERENCES users (id),
  CONSTRAINT fk_book_policy FOREIGN KEY (policy_id) REFERENCES payment_policies (id),
  CONSTRAINT ck_booking_currency CHECK (currency = 'INR'),
  CONSTRAINT ck_booking_amount CHECK (base_minor = discount_minor + quote_minor),
  CONSTRAINT ck_booking_mode CHECK (commission_bps <= 10000 AND (collection_mode <> 'DIRECT' OR commission_bps = 0)),
  CONSTRAINT ck_booking_window CHECK (status IN ('UNMATCHED','CANCELLED') OR (vendor_id IS NOT NULL AND resource_id IS NOT NULL AND scheduled_start_at IS NOT NULL AND occupied_until IS NOT NULL AND scheduled_start_at < occupied_until)),
  KEY ix_book_resource_overlap (resource_id, status, scheduled_start_at, occupied_until),
  KEY ix_book_customer_page (customer_user_id, id),
  KEY ix_book_admin_city (area_id, status, id),
  KEY ix_book_vendor_queue (vendor_id, status, scheduled_start_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE booking_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  booking_id BIGINT UNSIGNED NOT NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  event_type VARCHAR(48) NOT NULL,
  from_status VARCHAR(24) NULL,
  to_status VARCHAR(24) NULL,
  note VARCHAR(500) NULL,
  details_json JSON NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_be_booking FOREIGN KEY (booking_id) REFERENCES bookings (id),
  CONSTRAINT fk_be_actor FOREIGN KEY (actor_user_id) REFERENCES users (id),
  KEY ix_be_timeline (booking_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE booking_extras (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  booking_id BIGINT UNSIGNED NOT NULL,
  public_id CHAR(26) NOT NULL,
  requested_by BIGINT UNSIGNED NOT NULL,
  reason_code ENUM('PART','LABOUR','ADDITIONAL_SCOPE') NOT NULL,
  notes VARCHAR(220) NULL,
  amount_minor INT UNSIGNED NOT NULL,
  status ENUM('PENDING','DECLINED','APPROVED','PAID','VOID','REFUNDED') NOT NULL,
  decided_by BIGINT UNSIGNED NULL,
  decided_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_extra_booking FOREIGN KEY (booking_id) REFERENCES bookings (id),
  CONSTRAINT fk_extra_request FOREIGN KEY (requested_by) REFERENCES users (id),
  CONSTRAINT fk_extra_decider FOREIGN KEY (decided_by) REFERENCES users (id),
  CONSTRAINT uq_extra_public UNIQUE (public_id),
  CONSTRAINT uq_extra_booking_once UNIQUE (booking_id),
  CONSTRAINT ck_extra_amount CHECK (amount_minor BETWEEN 100 AND 10000000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE booking_ratings (
  booking_id BIGINT UNSIGNED PRIMARY KEY,
  score TINYINT UNSIGNED NOT NULL,
  comment VARCHAR(500) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_rating_booking FOREIGN KEY (booking_id) REFERENCES bookings (id),
  CONSTRAINT ck_rating_score CHECK (score BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE subscription_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(26) NOT NULL,
  customer_user_id BIGINT UNSIGNED NULL,
  vendor_id BIGINT UNSIGNED NULL,
  plan_price_id BIGINT UNSIGNED NOT NULL,
  amount_minor INT UNSIGNED NOT NULL,
  plan_code VARCHAR(24) NOT NULL,
  term_months TINYINT UNSIGNED NOT NULL,
  discount_minor INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('OPEN','PAID','VOID','REFUND_REVIEW','REFUNDED') NOT NULL DEFAULT 'OPEN',
  created_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT uq_suborder_public UNIQUE (public_id),
  CONSTRAINT fk_so_customer FOREIGN KEY (customer_user_id) REFERENCES customer_profiles (user_id),
  CONSTRAINT fk_so_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_so_plan FOREIGN KEY (plan_price_id) REFERENCES plan_prices (id),
  CONSTRAINT fk_so_user FOREIGN KEY (created_by) REFERENCES users (id),
  CONSTRAINT ck_so_subject CHECK ((customer_user_id IS NOT NULL AND vendor_id IS NULL AND plan_code = 'CUSTOMER_PLUS' AND term_months IN (1,12)) OR (customer_user_id IS NULL AND vendor_id IS NOT NULL AND plan_code IN ('PRO_REGULAR','PRO_PREMIUM','AGENCY_REGULAR','AGENCY_PREMIUM') AND term_months IN (1,3,12))),
  CONSTRAINT ck_so_amount CHECK (amount_minor > 0),
  KEY ix_so_customer_orders (customer_user_id, id),
  KEY ix_so_vendor_orders (vendor_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE subscription_terms (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  subscription_order_id BIGINT UNSIGNED NOT NULL,
  start_at DATETIME(6) NOT NULL,
  end_at DATETIME(6) NOT NULL,
  status ENUM('GRANTED','SUPERSEDED','REVOKED') NOT NULL DEFAULT 'GRANTED',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_term_order FOREIGN KEY (subscription_order_id) REFERENCES subscription_orders (id),
  CONSTRAINT uq_term_grant_once UNIQUE (subscription_order_id),
  CONSTRAINT ck_term_window CHECK (start_at < end_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE payment_intents (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(26) NOT NULL,
  booking_id BIGINT UNSIGNED NULL,
  extra_id BIGINT UNSIGNED NULL,
  subscription_order_id BIGINT UNSIGNED NULL,
  purpose ENUM('BOOKING','EXTRA','SUBSCRIPTION') NOT NULL,
  payee_mode ENUM('PLATFORM','DIRECT') NOT NULL,
  payee_vendor_id BIGINT UNSIGNED NULL,
  amount_minor INT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'INR',
  status ENUM('OPEN','CAPTURED','VOID','REFUNDED') NOT NULL DEFAULT 'OPEN',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT uq_intent_public UNIQUE (public_id),
  CONSTRAINT uq_intent_booking UNIQUE (booking_id),
  CONSTRAINT uq_intent_extra UNIQUE (extra_id),
  CONSTRAINT uq_intent_membership UNIQUE (subscription_order_id),
  CONSTRAINT fk_intent_booking FOREIGN KEY (booking_id) REFERENCES bookings (id),
  CONSTRAINT fk_intent_extra FOREIGN KEY (extra_id) REFERENCES booking_extras (id),
  CONSTRAINT fk_intent_order FOREIGN KEY (subscription_order_id) REFERENCES subscription_orders (id),
  CONSTRAINT fk_intent_payee FOREIGN KEY (payee_vendor_id) REFERENCES vendors (id),
  CONSTRAINT ck_intent_target CHECK ((purpose = 'BOOKING' AND booking_id IS NOT NULL AND extra_id IS NULL AND subscription_order_id IS NULL)
OR (purpose = 'EXTRA' AND booking_id IS NULL AND extra_id IS NOT NULL AND subscription_order_id IS NULL)
OR (purpose = 'SUBSCRIPTION' AND booking_id IS NULL AND extra_id IS NULL AND subscription_order_id IS NOT NULL AND payee_mode = 'PLATFORM')),
  CONSTRAINT ck_intent_payee_mode CHECK ((payee_mode = 'PLATFORM' AND payee_vendor_id IS NULL) OR (payee_mode = 'DIRECT' AND payee_vendor_id IS NOT NULL)),
  CONSTRAINT ck_intent_currency CHECK (currency = 'INR')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE payment_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(26) NOT NULL,
  payment_intent_id BIGINT UNSIGNED NOT NULL,
  adapter ENUM('MOCK','CASHFREE','RAZORPAY') NOT NULL,
  gateway ENUM('CASHFREE','RAZORPAY') NOT NULL,
  merchant_context VARCHAR(100) COLLATE utf8mb4_bin NOT NULL,
  method ENUM('UPI','CARD','NET_BANKING','UNKNOWN') NOT NULL DEFAULT 'UNKNOWN',
  provider_order_ref VARCHAR(128) COLLATE utf8mb4_bin NULL,
  provider_payment_ref VARCHAR(128) COLLATE utf8mb4_bin NULL,
  operation_key CHAR(36) COLLATE utf8mb4_bin NOT NULL,
  status ENUM('CREATED','PENDING','FAILED','CANCELLED','CAPTURED','REVIEW') NOT NULL,
  failure_code VARCHAR(80) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  CONSTRAINT uq_attempt_public UNIQUE (public_id),
  CONSTRAINT uq_attempt_operation UNIQUE (operation_key),
  CONSTRAINT uq_attempt_gateway_payment UNIQUE (adapter, merchant_context, provider_payment_ref),
  CONSTRAINT fk_attempt_intent FOREIGN KEY (payment_intent_id) REFERENCES payment_intents (id),
  KEY ix_attempt_intent_status (payment_intent_id, status),
  KEY ix_attempt_provider_order (adapter, merchant_context, provider_order_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE payment_receipts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  payment_intent_id BIGINT UNSIGNED NOT NULL,
  payment_attempt_id BIGINT UNSIGNED NOT NULL,
  public_reference VARCHAR(44) NOT NULL,
  captured_minor INT UNSIGNED NOT NULL,
  captured_at DATETIME(6) NOT NULL,
  CONSTRAINT uq_receipt_once UNIQUE (payment_intent_id),
  CONSTRAINT uq_receipt_attempt UNIQUE (payment_attempt_id),
  CONSTRAINT uq_receipt_ref UNIQUE (public_reference),
  CONSTRAINT fk_receipt_intent FOREIGN KEY (payment_intent_id) REFERENCES payment_intents (id),
  CONSTRAINT fk_receipt_attempt FOREIGN KEY (payment_attempt_id) REFERENCES payment_attempts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE gateway_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  adapter ENUM('MOCK','CASHFREE','RAZORPAY') NOT NULL,
  merchant_context VARCHAR(100) COLLATE utf8mb4_bin NOT NULL,
  event_key VARCHAR(160) COLLATE utf8mb4_bin NOT NULL,
  event_type VARCHAR(100) NOT NULL,
  provider_order_ref VARCHAR(128) COLLATE utf8mb4_bin NULL,
  provider_payment_ref VARCHAR(128) COLLATE utf8mb4_bin NULL,
  payload_ciphertext MEDIUMBLOB NOT NULL,
  status ENUM('PENDING','PROCESSED','RETRY','REVIEW') NOT NULL DEFAULT 'PENDING',
  attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  next_run_at DATETIME(6) NOT NULL,
  processed_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT uq_gateway_event_once UNIQUE (adapter, merchant_context, event_key),
  KEY ix_gateway_inbox (status, next_run_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE refunds (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(26) NOT NULL,
  payment_attempt_id BIGINT UNSIGNED NOT NULL,
  requested_by BIGINT UNSIGNED NULL,
  approved_by BIGINT UNSIGNED NULL,
  amount_minor INT UNSIGNED NOT NULL,
  reason VARCHAR(300) NOT NULL,
  operation_key CHAR(36) COLLATE utf8mb4_bin NOT NULL,
  provider_refund_ref VARCHAR(128) COLLATE utf8mb4_bin NULL,
  status ENUM('REQUESTED','APPROVED','PENDING','SUCCEEDED','FAILED','REVIEW') NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_refund_attempt FOREIGN KEY (payment_attempt_id) REFERENCES payment_attempts (id),
  CONSTRAINT fk_refund_actor FOREIGN KEY (requested_by) REFERENCES users (id),
  CONSTRAINT fk_refund_approver FOREIGN KEY (approved_by) REFERENCES users (id),
  CONSTRAINT ck_refund_dual_control CHECK (approved_by IS NULL OR requested_by IS NULL OR approved_by <> requested_by),
  CONSTRAINT uq_refund_public UNIQUE (public_id),
  CONSTRAINT uq_refund_operation UNIQUE (operation_key),
  CONSTRAINT ck_refund_amount CHECK (amount_minor > 0),
  KEY ix_refund_attempt_state (payment_attempt_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE settlement_batches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(26) NOT NULL,
  city_id BIGINT UNSIGNED NOT NULL,
  period_end_at DATETIME(6) NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  approved_by BIGINT UNSIGNED NULL,
  status ENUM('DRAFT','APPROVED','PROCESSING','COMPLETED','PARTIAL','VOID') NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_batch_city FOREIGN KEY (city_id) REFERENCES cities (id),
  CONSTRAINT fk_batch_creator FOREIGN KEY (created_by) REFERENCES users (id),
  CONSTRAINT fk_batch_approver FOREIGN KEY (approved_by) REFERENCES users (id),
  CONSTRAINT uq_batch_public UNIQUE (public_id),
  KEY ix_batch_period (city_id, period_end_at),
  CONSTRAINT ck_batch_dual_control CHECK (approved_by IS NULL OR approved_by <> created_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE settlement_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  batch_id BIGINT UNSIGNED NOT NULL,
  booking_id BIGINT UNSIGNED NOT NULL,
  vendor_id BIGINT UNSIGNED NOT NULL,
  payout_account_id BIGINT UNSIGNED NOT NULL,
  gross_minor INT UNSIGNED NOT NULL,
  commission_minor INT UNSIGNED NOT NULL,
  net_minor INT UNSIGNED NOT NULL,
  status ENUM('RESERVED','PROCESSING','PAID','FAILED','REVIEW') NOT NULL,
  operation_key CHAR(36) COLLATE utf8mb4_bin NOT NULL,
  transfer_ref VARCHAR(128) COLLATE utf8mb4_bin NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_si_batch FOREIGN KEY (batch_id) REFERENCES settlement_batches (id),
  CONSTRAINT fk_si_book FOREIGN KEY (booking_id) REFERENCES bookings (id),
  CONSTRAINT fk_si_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id),
  CONSTRAINT fk_si_account FOREIGN KEY (payout_account_id) REFERENCES vendor_payout_accounts (id),
  CONSTRAINT uq_si_booking_once UNIQUE (booking_id),
  CONSTRAINT uq_si_operation UNIQUE (operation_key),
  CONSTRAINT ck_si_balance CHECK (gross_minor = commission_minor + net_minor),
  KEY ix_si_vendor_queue (vendor_id, status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE outbox_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_type VARCHAR(72) NOT NULL,
  dedupe_key VARCHAR(160) COLLATE utf8mb4_bin NOT NULL,
  payload_json JSON NOT NULL,
  status ENUM('PENDING','PROCESSING','SENT','RETRY','DEAD') NOT NULL DEFAULT 'PENDING',
  attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  next_run_at DATETIME(6) NOT NULL,
  locked_until DATETIME(6) NULL,
  last_error_code VARCHAR(80) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT uq_outbox_dedupe UNIQUE (dedupe_key),
  KEY ix_outbox_work (status, next_run_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  event_key VARCHAR(160) COLLATE utf8mb4_bin NOT NULL,
  title VARCHAR(100) NOT NULL,
  message VARCHAR(400) NOT NULL,
  target_type VARCHAR(32) NOT NULL,
  target_public_id CHAR(26) NULL,
  read_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT fk_notify_user FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT uq_notify_once UNIQUE (user_id, event_key),
  KEY ix_notify_inbox (user_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE idempotency_keys (
  user_id BIGINT UNSIGNED NOT NULL,
  operation VARCHAR(80) NOT NULL,
  client_key CHAR(36) COLLATE utf8mb4_bin NOT NULL,
  request_digest CHAR(64) COLLATE utf8mb4_bin NOT NULL,
  status_code SMALLINT UNSIGNED NULL,
  response_json JSON NULL,
  expires_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (user_id, operation, client_key),
  CONSTRAINT fk_idem_user FOREIGN KEY (user_id) REFERENCES users (id),
  KEY ix_idem_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
