-- Replace each placeholder with a correctly quoted value before importing.
-- Generate the password hash locally with: php tools/make_password_hash.php "<password>"
INSERT INTO users (name, email, `password`, role)
VALUES (
    '<ADMIN_NAME>',
    '<ADMIN_EMAIL>',
    '<PASSWORD_HASH>',
    'admin'
);
