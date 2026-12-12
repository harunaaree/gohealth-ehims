CREATE TABLE healthcare_providers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    facility_name VARCHAR(150) NOT NULL,
    state VARCHAR(80) NOT NULL,
    lga VARCHAR(100) NOT NULL,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_healthcare_providers_location_name (state, lga, facility_name),
    KEY idx_healthcare_providers_status (status),
    KEY idx_healthcare_providers_state_lga (state, lga),
    CONSTRAINT chk_healthcare_providers_state CHECK (BINARY state = BINARY 'Gombe'),
    CONSTRAINT chk_healthcare_providers_lga CHECK (
        BINARY lga IN (
            BINARY 'Akko',
            BINARY 'Balanga',
            BINARY 'Billiri',
            BINARY 'Dukku',
            BINARY 'Funakaye',
            BINARY 'Gombe',
            BINARY 'Kaltungo',
            BINARY 'Kwami',
            BINARY 'Nafada',
            BINARY 'Shongom',
            BINARY 'Yamaltu/Deba'
        )
    )
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

-- Future beneficiary migrations must use ON DELETE RESTRICT for this relationship.
