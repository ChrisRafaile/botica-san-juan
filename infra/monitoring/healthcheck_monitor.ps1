<#
.SYNOPSIS
    Monitor de salud de la API (umbral M1: alerta tras 2 fallos seguidos).

.DESCRIPTION
    Comprueba GET <ApiBase>/health y <ApiBase>/health/db. Una caida de red o un
    servidor detenido cuentan como fallo (antes abortaban el script sin alertar).

    - Sin -IntervaloSeg: una sola comprobacion. Sale con 0 si todo esta bien y con 1
      (mensaje ALERTA y webhook opcional) si algo falla. Es el modo de la tarea diaria.
    - Con -IntervaloSeg N: vigila en bucle cada N segundos, escribe cada comprobacion
      con marca de tiempo en la bitacora, emite ALERTA al llegar a -FallosParaAlerta
      fallos seguidos y RECUPERADO cuando el servicio vuelve.

.EXAMPLE
    pwsh -File infra/monitoring/healthcheck_monitor.ps1 -ApiBase http://127.0.0.1:8083/api
    pwsh -File infra/monitoring/healthcheck_monitor.ps1 -ApiBase http://127.0.0.1:8083/api -IntervaloSeg 10 -DuracionMin 5
#>
param(
  [string]$ApiBase = 'https://api.tu-dominio.com/api',
  [string]$WebhookUrl = '',
  [int]$IntervaloSeg = 0,
  [int]$FallosParaAlerta = 2,
  [int]$DuracionMin = 0,
  [string]$Bitacora = ''
)

$ErrorActionPreference = 'Stop'

function Escribir([string]$linea) {
  $marca = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss.fff')
  $texto = "$marca  $linea"
  Write-Host $texto
  if ($Bitacora) { Add-Content -Path $Bitacora -Value $texto -Encoding UTF8 }
}

function Test-Health {
  param([string]$Url)
  try {
    $response = Invoke-WebRequest -Uri $Url -Method GET -SkipHttpErrorCheck -TimeoutSec 10
  } catch {
    return [pscustomobject]@{ Ok = $false; Detalle = 'sin respuesta' }
  }
  if ([int]$response.StatusCode -ne 200) {
    return [pscustomobject]@{ Ok = $false; Detalle = "HTTP $([int]$response.StatusCode)" }
  }
  try {
    $json = $response.Content | ConvertFrom-Json
    return [pscustomobject]@{ Ok = ($json.status -eq 'ok'); Detalle = "HTTP 200 status=$($json.status)" }
  } catch {
    return [pscustomobject]@{ Ok = $false; Detalle = 'HTTP 200 sin JSON' }
  }
}

function Notificar([string]$mensaje) {
  if (-not $WebhookUrl) { return }
  try {
    Invoke-RestMethod -Method POST -Uri $WebhookUrl -ContentType 'application/json' -Body (@{ text = $mensaje } | ConvertTo-Json) | Out-Null
  } catch {
    Escribir "No se pudo notificar al webhook: $($_.Exception.Message)"
  }
}

function Comprobar {
  $app = Test-Health -Url "$ApiBase/health"
  $db = Test-Health -Url "$ApiBase/health/db"
  return [pscustomobject]@{ Ok = ($app.Ok -and $db.Ok); App = $app; Db = $db }
}

# ---------------------------------------------------------------- una sola vez
if ($IntervaloSeg -le 0) {
  $r = Comprobar
  if ($r.Ok) { Write-Host 'HEALTH OK'; exit 0 }
  $message = "ALERTA healthcheck: app_ok=$($r.App.Ok) db_ok=$($r.Db.Ok) api=$ApiBase"
  Write-Error $message -ErrorAction Continue
  Notificar $message
  exit 1
}

# ---------------------------------------------------------------- vigilancia
Escribir "MONITOR iniciado: $ApiBase cada $IntervaloSeg s; alerta tras $FallosParaAlerta fallos seguidos"
$fin = if ($DuracionMin -gt 0) { (Get-Date).AddMinutes($DuracionMin) } else { [datetime]::MaxValue }
$seguidos = 0
$primerFallo = $null
$alertaEmitida = $false

while ((Get-Date) -lt $fin) {
  $r = Comprobar
  if ($r.Ok) {
    if ($alertaEmitida) {
      $caido = [math]::Round(((Get-Date) - $primerFallo).TotalSeconds, 1)
      Escribir "RECUPERADO: app y db responden 200 (caida detectada durante $caido s)"
      Notificar "RECUPERADO healthcheck: $ApiBase"
    } else {
      Escribir "OK      app=$($r.App.Detalle) db=$($r.Db.Detalle)"
    }
    $seguidos = 0; $primerFallo = $null; $alertaEmitida = $false
  } else {
    $seguidos++
    if (-not $primerFallo) { $primerFallo = Get-Date }
    Escribir "FALLO $seguidos/$FallosParaAlerta  app=$($r.App.Detalle) db=$($r.Db.Detalle)"
    if ($seguidos -ge $FallosParaAlerta -and -not $alertaEmitida) {
      $alertaEmitida = $true
      $mensaje = "ALERTA healthcheck: $seguidos fallos seguidos en $ApiBase (app_ok=$($r.App.Ok) db_ok=$($r.Db.Ok))"
      Escribir $mensaje
      Notificar $mensaje
    }
  }
  Start-Sleep -Seconds $IntervaloSeg
}
Escribir 'MONITOR detenido'
