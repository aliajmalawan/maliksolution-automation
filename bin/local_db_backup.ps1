<#
LOCAL ONLY - backups of the local XAMPP MariaDB before the Human Handover migrations. Backups are written OUTSIDE the repository.

  Logical (server running):   powershell -File bin\local_db_backup.ps1 -Mode Logical
  Physical (server STOPPED):  powershell -File bin\local_db_backup.ps1 -Mode Physical

Logical : mysqldump of awan_solutions WITHOUT the damaged audit_logs table (a plain dump fails on it), single transaction, routines/triggers/events,
          then checks the file ends with "Dump completed" and writes a SHA-256 next to it. No password is ever put on the command line or printed:
          if root has a password, put it in a defaults file OUTSIDE the repo (a [client] section with user= and password=) and pass -DefaultsFile.
Physical: refuses to run while mysqld is running or port 3306 is listening (you stop MariaDB first in the XAMPP Control Panel), then copies the whole
          data directory (ibdata1, ib_logfile*, every database folder - including the damaged audit_logs.ibd, kept as evidence) and checks that the
          copy has the same file count and total bytes as the source. It never starts or stops MariaDB itself.
Neither mode writes to any database, and neither prints credentials or password hashes.
#>
param(
    [Parameter(Mandatory = $true)][ValidateSet('Logical', 'Physical')][string]$Mode,
    [string]$Database = 'awan_solutions',
    [string]$XamppMysql = 'C:\xampp\mysql',
    [string]$BackupRoot = (Join-Path $env:USERPROFILE 'backups\awan_solutions'),
    [string]$DefaultsFile = ''
)
$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$stamp = Get-Date -Format 'yyyyMMdd_HHmmss'
$dest = Join-Path $BackupRoot $stamp
if ($dest.StartsWith($repo, [System.StringComparison]::OrdinalIgnoreCase)) { throw "Backup destination must be outside the repository ($repo)." }
New-Item -ItemType Directory -Path $dest -Force | Out-Null
Write-Host "Destination: $dest"

if ($Mode -eq 'Logical') {
    $dump = Join-Path $XamppMysql 'bin\mysqldump.exe'
    if (-not (Test-Path $dump)) { throw "mysqldump not found at $dump" }
    $file = Join-Path $dest ("{0}_logical_{1}.sql" -f $Database, $stamp)
    $argsList = @()
    if ($DefaultsFile -ne '') {
        if (-not (Test-Path $DefaultsFile)) { throw "Defaults file not found." }
        if ((Resolve-Path $DefaultsFile).Path.StartsWith($repo, [System.StringComparison]::OrdinalIgnoreCase)) { throw 'The defaults file must be outside the repository.' }
        $argsList += "--defaults-extra-file=$DefaultsFile"      # must be the first option
    } else { $argsList += '-u'; $argsList += 'root' }
    $argsList += @('--single-transaction', '--skip-lock-tables', '--routines', '--triggers', '--events', '--default-character-set=utf8mb4',
                   "--ignore-table=$Database.audit_logs", "--result-file=$file", $Database)
    & $dump @argsList
    if ($LASTEXITCODE -ne 0) { throw "mysqldump failed (exit $LASTEXITCODE). Nothing was written to the database." }
    $tail = (Get-Content -Path $file -Tail 3) -join "`n"
    if ($tail -notmatch 'Dump completed') { throw 'The dump does not end with "Dump completed": it is incomplete. Do not use it.' }
    $size = (Get-Item $file).Length
    if ($size -lt 20000) { throw "The dump is suspiciously small ($size bytes)." }
    $hash = (Get-FileHash -Algorithm SHA256 -Path $file).Hash
    Set-Content -Path ($file + '.sha256') -Value "$hash  $(Split-Path $file -Leaf)"
    $tables = (Select-String -Path $file -Pattern '^CREATE TABLE ' | Measure-Object).Count
    Write-Host "OK  logical dump: $file"
    Write-Host ("    {0:N0} bytes, {1} tables, SHA-256 {2}" -f $size, $tables, $hash)
    Write-Host '    audit_logs is excluded on purpose (the table is damaged). The dump contains password hashes: keep it private.'
    Write-Host "    Use it with:  php bin\local_handover_migrate.php --apply --confirm-db=$Database --backup-file=""$file"""
}
else {
    $data = Join-Path $XamppMysql 'data'
    if (-not (Test-Path (Join-Path $data 'ibdata1'))) { throw "No ibdata1 in $data - wrong data directory?" }
    $running = Get-Process -Name mysqld, mariadbd -ErrorAction SilentlyContinue
    if ($running) { throw 'MariaDB is still running. Stop it in the XAMPP Control Panel (Stop on MySQL), wait until it is stopped, then run this again.' }
    $listen = Get-NetTCPConnection -LocalPort 3306 -State Listen -ErrorAction SilentlyContinue
    if ($listen) { throw 'Something is still listening on port 3306. Stop MariaDB first.' }
    $copy = Join-Path $dest 'data'
    $free = (Get-PSDrive -Name ($dest.Substring(0, 1))).Free
    $need = (Get-ChildItem -Path $data -Recurse -File -Force | Measure-Object -Property Length -Sum).Sum
    if ($free -lt ($need * 1.2)) { throw ('Not enough free space: need about {0:N0} bytes.' -f ($need * 1.2)) }
    robocopy $data $copy /E /COPY:DAT /R:1 /W:1 /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "robocopy failed (exit $LASTEXITCODE)." }
    $src = Get-ChildItem -Path $data -Recurse -File -Force | Measure-Object -Property Length -Sum
    $dst = Get-ChildItem -Path $copy -Recurse -File -Force | Measure-Object -Property Length -Sum
    if ($src.Count -ne $dst.Count -or $src.Sum -ne $dst.Sum) { throw ("Copy mismatch: source {0} files / {1:N0} bytes, copy {2} files / {3:N0} bytes." -f $src.Count, $src.Sum, $dst.Count, $dst.Sum) }
    foreach ($f in 'ibdata1', "$Database\users.ibd", "$Database\audit_logs.ibd") {
        if ((Get-FileHash (Join-Path $data $f)).Hash -ne (Get-FileHash (Join-Path $copy $f)).Hash) { throw "Hash mismatch on $f" }
    }
    Write-Host ("OK  physical copy: {0}  ({1} files, {2:N0} bytes, spot-checked by SHA-256)" -f $copy, $dst.Count, $dst.Sum)
    Write-Host '    Start MariaDB again in the XAMPP Control Panel. To restore: stop MariaDB, rename data to data_broken, copy this folder back as data, start MariaDB.'
}
