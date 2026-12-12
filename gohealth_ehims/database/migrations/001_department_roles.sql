-- GOHEALTH EHIMS department roles migration.
-- Target server inspected: MariaDB 10.11.16. This script uses stored
-- procedures, SIGNAL/RESIGNAL, and DELIMITER syntax supported by MariaDB 10.11.
-- Do not run until the pre-migration checks have been reviewed and execution
-- has been approved. Role-table changes are made in one InnoDB transaction.

-- Read-only pre-migration report. The apply procedure repeats these checks
-- inside its transaction before changing any role rows.
SELECT id, role_name
FROM roles
WHERE id IN (1, 2)
ORDER BY id;

SELECT id, role_name
FROM roles
WHERE role_name IN (
    'General Staff',
    'Enrolment Officer',
    'Audit Officer',
    'Reports Officer'
)
ORDER BY role_name;

DELIMITER //

DROP PROCEDURE IF EXISTS migration_001_department_roles_apply//

CREATE PROCEDURE migration_001_department_roles_apply()
BEGIN
    DECLARE v_admin_role_count INT DEFAULT 0;
    DECLARE v_staff_role_count INT DEFAULT 0;
    DECLARE v_existing_target_count INT DEFAULT 0;
    DECLARE v_initial_role_count INT DEFAULT 0;
    DECLARE v_final_role_count INT DEFAULT 0;
    DECLARE v_final_named_role_count INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT COUNT(*)
    INTO v_admin_role_count
    FROM roles
    WHERE id = 1 AND role_name = 'Administrator';

    IF v_admin_role_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Migration aborted: role ID 1 must exist as Administrator.';
    END IF;

    SELECT COUNT(*)
    INTO v_staff_role_count
    FROM roles
    WHERE id = 2 AND role_name = 'Staff';

    IF v_staff_role_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Migration aborted: role ID 2 must exist as Staff.';
    END IF;

    SELECT COUNT(*)
    INTO v_existing_target_count
    FROM roles
    WHERE role_name IN (
        'General Staff',
        'Enrolment Officer',
        'Audit Officer',
        'Reports Officer'
    );

    IF v_existing_target_count <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Migration aborted: one or more target role names already exist.';
    END IF;

    SELECT COUNT(*) INTO v_initial_role_count FROM roles;

    IF v_initial_role_count <> 2 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Migration aborted: expected exactly the two verified starting roles.';
    END IF;

    UPDATE roles
    SET role_name = 'General Staff'
    WHERE id = 2 AND role_name = 'Staff';

    IF ROW_COUNT() <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Migration aborted: the Staff role could not be renamed safely.';
    END IF;

    INSERT INTO roles (role_name)
    VALUES ('Enrolment Officer'), ('Audit Officer'), ('Reports Officer');

    SELECT COUNT(*) INTO v_final_role_count FROM roles;
    SELECT COUNT(*)
    INTO v_final_named_role_count
    FROM roles
    WHERE role_name IN (
        'Administrator',
        'General Staff',
        'Enrolment Officer',
        'Audit Officer',
        'Reports Officer'
    );

    IF v_final_role_count <> 5 OR v_final_named_role_count <> 5 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Migration aborted: the final role set is not exactly the five approved roles.';
    END IF;

    COMMIT;
END//

DELIMITER ;

CALL migration_001_department_roles_apply();

-- Final verification: each approved role and its unchanged user assignments.
SELECT expected.role_name, roles.id, COUNT(users.id) AS assigned_user_count
FROM (
    SELECT 'Administrator' AS role_name
    UNION ALL SELECT 'General Staff'
    UNION ALL SELECT 'Enrolment Officer'
    UNION ALL SELECT 'Audit Officer'
    UNION ALL SELECT 'Reports Officer'
) AS expected
LEFT JOIN roles ON roles.role_name = expected.role_name
LEFT JOIN users ON users.role_id = roles.id
GROUP BY expected.role_name, roles.id
ORDER BY FIELD(
    expected.role_name,
    'Administrator',
    'General Staff',
    'Enrolment Officer',
    'Audit Officer',
    'Reports Officer'
);

SELECT COUNT(*) AS total_user_count
FROM users;

DROP PROCEDURE migration_001_department_roles_apply;
