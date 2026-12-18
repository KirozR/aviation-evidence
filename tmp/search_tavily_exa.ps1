# PowerShell script for Tavily vs Exa comparison
# Read events from SQLite database directly

$DatabasePath = "C:\Users\ACER\OneDrive - refly.org\Documentos\Default Project\aviation-evidence\database\database.sqlite"
$Results = @{
    Events = @()
    Tavily = @()
    Exa = @()
}

# Get 3 trusted events from SQLite
$query = @"
SELECT id, airport_id, country_id, event_type, start_date, end_date, description, source_url, grade
FROM eoc_events 
WHERE is_verified = 1 
  AND source_url IS NOT NULL 
  AND source_url != '' 
  AND grade IN ('official_record', 'reputable_reporting')
  AND source_url NOT LIKE '%google.com%'
ORDER BY start_date ASC
LIMIT 100;
"@

# Execute SQLite query
$eventsData = sqlite3 $DatabasePath "$query" 2>$null

if (-not $eventsData) {
    # Try with dotTrace or use raw query via .NET
    Add-Type -AssemblyName System.Data.SQLite
    $connString = "Data Source=$DatabasePath;Version=3;"
    $conn = New-Object System.Data.SQLite.SQLiteConnection($connString)
    $conn.Open()
    $cmd = $conn.CreateCommand()
    $cmd.CommandText = $query
    $reader = $cmd.ExecuteReader()
    
    $rawEvents = @()
    while ($reader.Read()) {
        $rawEvents += [PSCustomObject]@{
            id = $reader["id"]
            airport_id = $reader["airport_id"]
            country_id = $reader["country_id"]
            event_type = $reader["event_type"]
            start_date = $reader["start_date"]
            end_date = $reader["end_date"]
            description = $reader["description"]
            source_url = $reader["source_url"]
            grade = $reader["grade"]
        }
    }
    $reader.Close()
    $conn.Close()
} else {
    Write-Host "Using sqlite3 CLI"
    $rawEvents = $eventsData | ConvertFrom-Json
}