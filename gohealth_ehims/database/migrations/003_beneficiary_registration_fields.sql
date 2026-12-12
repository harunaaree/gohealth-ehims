ALTER TABLE enrollees
    ADD COLUMN beneficiary_ref VARCHAR(30) NULL,
    ADD COLUMN sex ENUM('male', 'female') NULL,
    ADD COLUMN date_of_birth DATE NULL,
    ADD COLUMN residential_lga VARCHAR(100) NULL,
    ADD COLUMN healthcare_provider_id INT UNSIGNED NULL,
    ADD COLUMN photo_path VARCHAR(255) NULL,
    ADD UNIQUE KEY uq_enrollees_beneficiary_ref (beneficiary_ref),
    ADD KEY idx_enrollees_residential_lga (residential_lga),
    ADD KEY idx_enrollees_healthcare_provider_id (healthcare_provider_id),
    ADD CONSTRAINT chk_enrollees_residential_lga CHECK (
        residential_lga IS NULL
        OR BINARY residential_lga IN (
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
    ),
    ADD CONSTRAINT fk_enrollees_healthcare_provider
        FOREIGN KEY (healthcare_provider_id)
        REFERENCES healthcare_providers (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT;
