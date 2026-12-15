#Requires -Version 7.0
# Empaqueta la API para subirla por scp.
# Excluye lo que el host no necesita. .env se queda fuera: el del servidor no se pisa.
# Si PANADERIA_SCP_DESTINO está definido (usuario@host:ruta/), también hace el scp.
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$raiz = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$tar = Join-Path $PSScriptRoot 'panaderia.tar.gz'
$scpDestino = $env:PANADERIA_SCP_DESTINO

if (Test-Path -LiteralPath $tar) {
    Remove-Item -LiteralPath $tar -Force
}

$exclusiones = @(
    '--exclude=./.git'
    '--exclude=./.agents'
    '--exclude=./database'
    '--exclude=./vendor'
    '--exclude=./tests'
    '--exclude=./realeze'
    '--exclude=./.env'
    '--exclude=./.env.testing'
    '--exclude=./.env.local'
    '--exclude=./.env.backup'
    '--exclude=./storage/logs/*'
    '--exclude=./composer.phar'
    '--exclude=./composer-setup.php'
    '--exclude=./.phpunit.cache'
    '--exclude=./.phpunit.result.cache'
)

Push-Location $raiz
try {
    & tar.exe -czf $tar @exclusiones .
    if ($LASTEXITCODE -ne 0) {
        throw "tar falló con código $LASTEXITCODE"
    }
}
finally {
    Pop-Location
}

if (-not [string]::IsNullOrWhiteSpace($scpDestino)) {
    & scp $tar $scpDestino
    if ($LASTEXITCODE -ne 0) {
        throw "scp falló con código $LASTEXITCODE"
    }
}

Write-Host "Listo: $tar"
