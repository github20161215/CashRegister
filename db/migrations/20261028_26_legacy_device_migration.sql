-- Bootstrap canonical device registry from legacy tables. Safe to rerun.
INSERT INTO `tbl_registered_devices` (
  `shop_code`,`device_type`,`device_code`,`device_fingerprint_vector`,
  `device_fingerprint_hash`,`device_name`,`status`,
  `legacy_source_table`,`legacy_source_id`,
  `first_seen_at`,`last_seen_at`,`created_at`,`updated_at`
)
SELECT
  `shop_code`,
  'cashier',
  UPPER(REPLACE(`machine_code`,'-','')),
  JSON_OBJECT('version',1,'machineGuid',SHA2(UPPER(REPLACE(`machine_code`,'-','')),256)),
  SHA2(UPPER(REPLACE(`machine_code`,'-','')),256),
  COALESCE(NULLIF(`device_name`,''), CONCAT('收银台 ',(`terminal_no`+0))),
  'active',
  'tbl_device_binds',
  `id`,
  COALESCE(`bound_at`,`created_at`,NOW()),
  COALESCE(`unbound_at`,`bound_at`,`created_at`,NOW()),
  COALESCE(`created_at`,NOW()),
  NOW()
FROM `tbl_device_binds` b
WHERE b.`status`='正常'
  AND NOT EXISTS (
    SELECT 1 FROM `tbl_registered_devices` r
     WHERE r.`legacy_source_table`='tbl_device_binds'
       AND r.`legacy_source_id`=b.`id`
  );

INSERT INTO `tbl_registered_devices` (
  `shop_code`,`device_type`,`device_code`,`device_fingerprint_vector`,
  `device_fingerprint_hash`,`device_name`,`status`,
  `legacy_source_table`,`legacy_source_id`,
  `first_seen_at`,`last_seen_at`,`created_at`,`updated_at`
)
SELECT
  `shop_code`,
  'kds',
  `device_code`,
  NULL,
  NULL,
  COALESCE(NULLIF(`name`,''),`device_code`),
  IF(`status`=1,'active','disabled'),
  'tbl_kds_devices',
  `id`,
  COALESCE(`created_at`,NOW()),
  COALESCE(`updated_at`,`created_at`,NOW()),
  COALESCE(`created_at`,NOW()),
  NOW()
FROM `tbl_kds_devices` k
WHERE NOT EXISTS (
  SELECT 1 FROM `tbl_registered_devices` r
   WHERE r.`legacy_source_table`='tbl_kds_devices'
     AND r.`legacy_source_id`=k.`id`
);
