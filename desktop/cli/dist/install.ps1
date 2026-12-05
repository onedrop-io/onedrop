# Installs the `onedrop` command (WT-001): irm https://onedrop.io/cli.ps1 | iex
$ErrorActionPreference = 'Stop'

$base = if ($env:ONEDROP_DOWNLOADS) { $env:ONEDROP_DOWNLOADS } else { 'https://github.com/onedrop-io/onedrop/releases/download/desktop-latest' }
$arch = if ($env:PROCESSOR_ARCHITECTURE -eq 'ARM64') { 'aarch64' } else { 'x86_64' }
$target = "$arch-pc-windows-msvc"
$dir = if ($env:ONEDROP_INSTALL_DIR) { $env:ONEDROP_INSTALL_DIR } else { Join-Path $env:LOCALAPPDATA 'OneDrop\bin' }

$temp = Join-Path ([System.IO.Path]::GetTempPath()) ("onedrop-" + [guid]::NewGuid())
New-Item -ItemType Directory -Path $temp | Out-Null

try {
    Write-Host "Downloading onedrop for $target…"
    Invoke-WebRequest -Uri "$base/onedrop-$target.zip" -OutFile (Join-Path $temp 'onedrop.zip') -UseBasicParsing
    Expand-Archive -Path (Join-Path $temp 'onedrop.zip') -DestinationPath $temp -Force
    New-Item -ItemType Directory -Path $dir -Force | Out-Null
    Move-Item -Path (Join-Path $temp 'onedrop.exe') -Destination (Join-Path $dir 'onedrop.exe') -Force
} finally {
    Remove-Item -Recurse -Force $temp -ErrorAction SilentlyContinue
}

$path = [Environment]::GetEnvironmentVariable('Path', 'User')
if (-not ($path -split ';' | Where-Object { $_ -eq $dir })) {
    [Environment]::SetEnvironmentVariable('Path', ($path.TrimEnd(';') + ";$dir"), 'User')
    Write-Host "Added $dir to your PATH (open a new terminal)."
}

Write-Host "Installed onedrop in $dir."
Write-Host 'Next: cd into a repository and run  onedrop link'
