# Replacement-server recovery finalization (Phase 3)

This procedure recovers a signed package into a new, isolated `fh_recovery_<operation>`
database and a private quarantined media workspace. A separate finalization command may install
verified media into two explicitly chosen, empty replacement-server directories. It does not
configure or start the application, workers, scheduler, or web server, and it never declares
disaster-recovery readiness.

The recovered database remains quarantined for deliberate application configuration. Never select
the original production database or an existing application database. The recovery database
provisioner requires a fresh target and ownership marker; finalization verifies that marker and
the signed recovery result before touching media destinations.

## Materials and trust

Prepare these materials independently of the recovery package:

- The private recovery kit, independent backup-encryption key, application secrets, and approved
  local database provisioning credentials. The kit contains sensitive credentials and must remain
  a private file.
- The exact application release and matching `composer.lock`, with compatible PHP/Sodium and the
  supported database server and native client versions. Recovery does not run migrations.
- The trusted package-signing public key and matching key ID for the package being recovered.
  Keep a historical key registry independently. Following signing-key rotation, select the
  retained public key whose key ID matches that package; never trust a public key or key ID solely
  because it appears in the package.
- A separate Ed25519 key pair for authenticating replacement recovery results. Provision it out
  of band, not during recovery. Keep the raw 64-byte private key outside source control and the
  package, protect it with owner-only permissions/ACL, and use it only on the recovery host.
  Preserve the matching raw 32-byte public key and key ID independently for finalization. Do not
  reuse the package-signing pair. No key is generated automatically.
- An approved fresh operation ID and its matching target name, `fh_recovery_<operation>`, plus an
  isolated recovery root. The operation workspace must not overlap application media, backup
  workspace, or key locations.

This workflow uses the package's local encrypted artifact. It does not access R2 or the original
application database. Destination identity metadata in the signed descriptor must still match the
recovery kit.

## Replacement recovery

Review the selected package, kit, target database, recovery root, and result-signing key
independently. The separate `--approve-replacement` flag is required; the existing
`--approve-isolated` mode is unchanged.

    php app/Modules/BackupRestore/Console/recover.php --kit=/private/recovery-kit.json --package=/private/recovery-package.tar --approve-replacement --result-signing-key-file=/private/recovery-result-secret.key --result-signing-key-id=replacement-result-2026

The command first verifies the package signature against the separately trusted package key, then
validates package member hashes and sizes. It uses the existing isolated restore workflow to create
the fresh quarantined database and verify the recovered database and media. It does not import into
an existing database.

On success, the recovery workspace contains:

- `recovery-result.json` and its detached `recovery-result.sig`, authenticated by the separate
  recovery-result key.
- `replacement-checklist.txt`, which contains no secrets.
- The verified database and quarantined recovered media, retained under the existing recovery
  lifecycle.

The signed result binds the operation, workspace path and owner-marker hash, backup identity and
checksums, package-manifest checksum, replacement database identity and owner marker, release and
`composer.lock` checksum, database findings, and a checksum/count/size summary of verified media.
It contains no recovery-kit credentials, encryption keys, signing private keys, application
secrets, or `.env` values. The public key and its key ID are not embedded as a trust source.

If package temporary-file cleanup fails, the command reports both the recovery outcome and cleanup
outcome using sanitized codes. A successful recovery remains quarantined even if temporary package
cleanup needs operator attention.

## Media finalization

Keep application traffic, workers, scheduler, and web server stopped. Configure two absolute paths
to existing empty directories on the replacement server. They must be distinct, non-overlapping,
free of symlinks, and outside the recovery workspace, backup workspace, and key locations. The
finalizer refuses nonempty destinations and verifies the result signature, operation, workspace
owner marker, database ownership marker, application release, and media checksums before staging.

Use the separately preserved public key and the exact key ID used to sign this operation's result:

    php app/Modules/BackupRestore/Console/finalize-replacement.php --kit=/private/recovery-kit.json --trusted-result-public-key-file=/private/trusted-recovery-result-public.key --trusted-result-key-id=replacement-result-2026 --public-destination=/srv/fox-hema/storage/app/public --private-destination=/srv/fox-hema/storage/app/private --approve-finalization

The finalizer makes private staging directories beside each destination, streams and checks each
file, then renames the empty destination aside and the completed stage into place. It keeps the
recovered source tree and database unchanged. If a rename or verification fails, it attempts to
restore the original empty directories and leaves staged/recovered data for inspection; a rollback
failure is reported and must be resolved manually. Filesystem rename behavior varies; unsupported
operations fail closed rather than copying over existing media. Finalized files remain restricted
to the recovery process identity until an operator deliberately configures appropriate ownership
and permissions.

The finalizer performs only read-only verification against the loopback recovery database and
filesystem installation. It never writes, drops, truncates, or imports a database. The operation
is bound to the exact authenticated recovery result and its workspace ownership marker.
The owner marker proves that the database belongs to this recovery operation; it does not prove
that database contents remained unchanged after verification. Keep the database quarantined and
review the authenticated result and operation journal before deliberate application configuration.

The two destination parents must be configured as `BACKUP_REPLACEMENT_PUBLIC_MEDIA_PARENT` and
`BACKUP_REPLACEMENT_PRIVATE_MEDIA_PARENT`. They must be existing, non-symlink directories that are
not group/world writable on POSIX; each chosen empty destination must be their immediate child.
The finalizer takes exclusive destination-specific locks, shared across different recovery
operations targeting the same directories.

Each finalization appends fsynced stages to the private
`replacement-finalization.jsonl` operation journal and records the selected destination, stage,
and rollback directory names before copying. If the process is interrupted, do not rerun
finalization or delete/rename files automatically. Keep services stopped; inspect the journal and
the named stage/rollback/destination directories, compare their contents against the verified
workspace inventory, then manually restore the original empty directory names or complete the
rename sequence only after confirming every checksum. If state is ambiguous, preserve all copies
and obtain operator review. The log is recovery evidence, not an authorization source.
Accessibility checks cover the recovery process identity only. No broad permission or ownership
change is automatic; separately verify access for the application service identity.

## Deliberate application configuration and acceptance

After finalization, configure the matching application release, database connection, secrets,
media roots, and service ownership manually. Do not copy secrets into the result or checklist.
Preserve the recovered database and recovery workspace until the operator explicitly approves any
later lifecycle action. Do not automatically start application processes.

Before declaring disaster-recovery readiness, complete and document application acceptance checks
appropriate to the deployment, including authentication, critical business workflows, database
reads, media reads/uploads, and any required integrations. Review database/client compatibility,
permissions, and application behavior. The recovery result and finalizer output explicitly leave
readiness false; completing isolated restore verification or installing media alone is not
acceptance.

## Temporary disk capacity

Keep the downloaded TAR package intact. During recovery, temporary package extraction and the
recovery workspace hold separate encrypted-artifact copies while decryption, SQL preparation,
media extraction, and verification create additional data. Finalization temporarily stages another
copy of recovered media beside each destination.

Plan conservatively for at least: the full package size, two additional copies of the encrypted
artifact, three times the configured isolated-restore byte limit, the recovered media size again
for finalization staging, and filesystem/database overhead. Actual peak use depends on archive
compression, SQL expansion, the configured limits, and database engine files. Check free space on
each relevant filesystem before starting; do not lower existing limits or remove quarantined data
to make space during a recovery.
