<#
.SYNOPSIS
  Dump an iTestEMR offline (Microsoft Access) back-end to one CSV per table, for migration to Nexus.

.DESCRIPTION
  iTestEMR's offline edition keeps all data in an encrypted Access file on the clinic server,
  e.g. C:\dropbox\xxfilemain.accdb (the install's front-end .accde/.mdb only hold linked tables).
  This exports every non-empty table to <Out>\<TableName>.csv. Hand the folder to:
      php artisan itestemr:from-access <Out> --zip
  which converts it to the capture files Legacy Imports uploads.

  Needs the Microsoft Access Database Engine (ACE OLE DB) installed — present wherever iTestEMR runs.
  Reads the database read-only; it does not change the clinic's data.

.PARAMETER Accdb
  Path to the back-end .accdb (e.g. C:\dropbox\xxfilemain.accdb). Copy it out first and dump the copy.

.PARAMETER Password
  The database password (embedded in the install as "MS Access;PWD=..."). Omit if the file is not encrypted.

.PARAMETER Out
  Output directory for the CSV dump (created if missing).

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File itestemr-access-dump.ps1 -Accdb C:\dropbox\xxfilemain.accdb -Password <db-password> -Out C:\temp\itest-dump
#>
param(
  [Parameter(Mandatory = $true)][string]$Accdb,
  [string]$Password = '',
  [Parameter(Mandatory = $true)][string]$Out
)

$ErrorActionPreference = 'Stop'
if (-not (Test-Path $Accdb)) { throw "Database not found: $Accdb" }
New-Item -ItemType Directory -Force $Out | Out-Null

$provider = $null
foreach ($p in 'Microsoft.ACE.OLEDB.16.0', 'Microsoft.ACE.OLEDB.12.0') {
  try { $null = New-Object System.Data.OleDb.OleDbConnection("Provider=$p;Data Source=$Accdb;"); $provider = $p; break } catch {}
}
if (-not $provider) { throw "Microsoft Access Database Engine (ACE OLE DB) not found. Install the Access runtime, then retry." }

$cs = "Provider=$provider;Data Source=$Accdb;Mode=Read;"
if ($Password -ne '') { $cs += "Jet OLEDB:Database Password=$Password;" }

$conn = New-Object System.Data.OleDb.OleDbConnection($cs)
try { $conn.Open() }
catch { throw "Could not open the database. If it is encrypted, pass -Password. ($($_.Exception.Message))" }

$tables = $conn.GetSchema('Tables') |
  Where-Object { $_.TABLE_TYPE -eq 'TABLE' -and $_.TABLE_NAME -notlike 'MSys*' -and $_.TABLE_NAME -notlike '~*' } |
  ForEach-Object { $_.TABLE_NAME }

$count = 0; $rowsTotal = 0
foreach ($t in $tables) {
  try {
    $cmd = $conn.CreateCommand(); $cmd.CommandText = "SELECT * FROM [$t]"
    $adapter = New-Object System.Data.OleDb.OleDbDataAdapter($cmd)
    $data = New-Object System.Data.DataTable
    [void]$adapter.Fill($data)
    if ($data.Rows.Count -gt 0) {
      $data | Export-Csv -Path (Join-Path $Out "$t.csv") -NoTypeInformation -Encoding UTF8
      $count++; $rowsTotal += $data.Rows.Count
      Write-Host ("  {0,-30} {1,8} rows" -f $t, $data.Rows.Count)
    }
  } catch {
    Write-Warning "Skipped $t : $($_.Exception.Message.Split([char]10)[0])"
  }
}
$conn.Close()
Write-Host ""
Write-Host "Dumped $count non-empty tables ($rowsTotal rows) to $Out" -ForegroundColor Green
Write-Host "Next: php artisan itestemr:from-access `"$Out`" --zip"
