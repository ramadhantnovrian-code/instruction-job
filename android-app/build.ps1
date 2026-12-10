# Build APK Instruction Job TANPA Gradle / internet (cukup Android SDK + JDK 17).
#   powershell -ExecutionPolicy Bypass -File android-app\build.ps1
# Hasil: download\instruction-job.apk + download\app.json (dibaca tombol Install / Update di web).
#
# Update aplikasi: naikkan android:versionCode (+1) dan android:versionName di AndroidManifest.xml, lalu build lagi.
# Kunci tanda tangan dibuat otomatis sekali di android-app\keystore\ (TIDAK di-commit).
# BACKUP folder keystore itu: tanpa kunci yang sama, APK baru tidak bisa meng-update aplikasi yang sudah terinstall.

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$web = Split-Path $root -Parent
$minSdk = 21
$targetSdk = 34

# ---------- tools ----------
$sdk = @($env:ANDROID_HOME, $env:ANDROID_SDK_ROOT, "$env:LOCALAPPDATA\Android\Sdk") | Where-Object { $_ -and (Test-Path $_) } | Select-Object -First 1
if (-not $sdk) { throw 'Android SDK tidak ditemukan (set ANDROID_HOME)' }
$bt = Get-ChildItem "$sdk\build-tools" -Directory | Where-Object { Test-Path "$($_.FullName)\d8.bat" } |
  Sort-Object { [version]($_.Name -replace '[^0-9.]', '') } -Descending | Select-Object -First 1 -ExpandProperty FullName
$androidJar = "$sdk\platforms\android-$targetSdk\android.jar"
if (-not (Test-Path $androidJar)) { throw "Butuh SDK Platform android-$targetSdk ($androidJar)" }

$jdk = @($env:JAVA_HOME, 'C:\Program Files\Android\Android Studio\jbr') | Where-Object { $_ -and (Test-Path "$_\bin\javac.exe") } | Select-Object -First 1
if (-not $jdk) { throw 'JDK 17 tidak ditemukan (set JAVA_HOME / install Android Studio)' }
$env:JAVA_HOME = $jdk
$env:Path = "$jdk\bin;$env:Path"
Write-Host "SDK: $sdk`nbuild-tools: $bt`nJDK: $jdk"

function Invoke-Tool([string]$exe, [string[]]$arguments) {
  & $exe @arguments
  if ($LASTEXITCODE -ne 0) { throw "$([IO.Path]::GetFileName($exe)) gagal (exit $LASTEXITCODE)" }
}

# ---------- versi ----------
$manifest = Get-Content "$root\AndroidManifest.xml" -Raw
$versionCode = [int]([regex]::Match($manifest, 'android:versionCode="(\d+)"').Groups[1].Value)
$versionName = [regex]::Match($manifest, 'android:versionName="([^"]+)"').Groups[1].Value
Write-Host "Versi: $versionName ($versionCode)"

# ---------- bersihkan ----------
$build = "$root\build"
if (Test-Path $build) { Remove-Item $build -Recurse -Force }
New-Item -ItemType Directory -Force "$build\gen", "$build\classes", "$build\dex" | Out-Null

# ---------- 1. resource ----------
Write-Host '[1/6] aapt2 compile + link'
Invoke-Tool "$bt\aapt2.exe" @('compile', '--dir', "$root\res", '-o', "$build\res.zip")
Invoke-Tool "$bt\aapt2.exe" @('link', '-o', "$build\base.apk", '-I', $androidJar,
  '--manifest', "$root\AndroidManifest.xml", '-A', "$root\assets", '--java', "$build\gen",
  '--min-sdk-version', "$minSdk", '--target-sdk-version', "$targetSdk", "$build\res.zip")

# ---------- 2. java ----------
Write-Host '[2/6] javac'
$libs = Get-ChildItem "$root\libs\*.jar" | ForEach-Object FullName
$sources = Get-ChildItem "$root\src", "$build\gen" -Recurse -Filter *.java | ForEach-Object FullName
Invoke-Tool "$jdk\bin\javac.exe" (@('-nowarn', '-Xlint:-options', '-encoding', 'UTF-8', '-source', '8', '-target', '8',
  '-bootclasspath', $androidJar, '-classpath', ($libs -join ';'), '-d', "$build\classes") + $sources)
Invoke-Tool "$jdk\bin\jar.exe" @('cf', "$build\classes.jar", '-C', "$build\classes", '.')

# ---------- 3. dex ----------
Write-Host '[3/6] d8'
Invoke-Tool "$bt\d8.bat" (@('--release', '--min-api', "$minSdk", '--lib', $androidJar, '--output', "$build\dex", "$build\classes.jar") + $libs)

# ---------- 4. gabung ----------
Write-Host '[4/6] tambah classes.dex'
Copy-Item "$build\base.apk" "$build\unsigned.apk"
Push-Location "$build\dex"
try { Invoke-Tool "$bt\aapt.exe" @('add', '-k', "$build\unsigned.apk", 'classes.dex') | Out-Null } finally { Pop-Location }
Invoke-Tool "$bt\zipalign.exe" @('-p', '-f', '4', "$build\unsigned.apk", "$build\aligned.apk")

# ---------- 5. tanda tangan ----------
Write-Host '[5/6] apksigner'
$ksDir = "$root\keystore"
$ks = "$ksDir\instruction-job.jks"
$ksProps = "$ksDir\keystore.properties"
if (-not (Test-Path $ks)) {
  New-Item -ItemType Directory -Force $ksDir | Out-Null
  $pw = -join ((48..57) + (65..90) + (97..122) | Get-Random -Count 24 | ForEach-Object { [char]$_ })
  Invoke-Tool "$jdk\bin\keytool.exe" @('-genkeypair', '-keystore', $ks, '-alias', 'instruction-job', '-keyalg', 'RSA',
    '-keysize', '2048', '-validity', '10000', '-storepass', $pw, '-keypass', $pw, '-dname', 'CN=Instruction Job, O=Instruction Job')
  "storePassword=$pw`r`nkeyAlias=instruction-job`r`n" | Out-File $ksProps -Encoding ascii
  Write-Host "Kunci baru dibuat: $ks  -> BACKUP folder keystore ini!" -ForegroundColor Yellow
}
$pwLine = (Get-Content $ksProps | Where-Object { $_ -like 'storePassword=*' } | Select-Object -First 1)
$pw = $pwLine.Substring('storePassword='.Length)

$outDir = "$web\download"
New-Item -ItemType Directory -Force $outDir | Out-Null
$apk = "$outDir\instruction-job.apk"
Invoke-Tool "$bt\apksigner.bat" @('sign', '--ks', $ks, '--ks-key-alias', 'instruction-job', '--ks-pass', "pass:$pw",
  '--key-pass', "pass:$pw", '--min-sdk-version', "$minSdk", '--out', $apk, "$build\aligned.apk")
Invoke-Tool "$bt\apksigner.bat" @('verify', $apk)
if (Test-Path "$apk.idsig") { Remove-Item "$apk.idsig" }

# ---------- 6. info versi untuk web ----------
Write-Host '[6/6] app.json'
$size = (Get-Item $apk).Length
$sha = (Get-FileHash $apk -Algorithm SHA256).Hash.ToLower()
$json = [ordered]@{ versionCode = $versionCode; versionName = $versionName; size = $size; sha256 = $sha; minSdk = $minSdk; built = (Get-Date -Format 'yyyy-MM-dd HH:mm') } | ConvertTo-Json
[IO.File]::WriteAllText("$outDir\app.json", $json, (New-Object Text.UTF8Encoding $false))

Write-Host ("OK -> {0} ({1:N0} KB)" -f $apk, ($size / 1KB)) -ForegroundColor Green
