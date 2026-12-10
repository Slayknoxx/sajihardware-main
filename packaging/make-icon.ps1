param(
    [string]$SourcePng = (Join-Path (Split-Path -Parent $PSScriptRoot) 'public\assets\dukani-icon.png'),
    [string]$OutFile = (Join-Path $PSScriptRoot 'build\dukani-pos.ico')
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path $SourcePng)) {
    throw "Logo not found: $SourcePng"
}

Add-Type -AssemblyName System.Drawing

$sizes = @(16, 24, 32, 48, 64, 128, 256)
$source = [System.Drawing.Image]::FromFile((Resolve-Path $SourcePng))
$payloads = New-Object System.Collections.ArrayList

try {
    foreach ($size in $sizes) {
        $bitmap = New-Object System.Drawing.Bitmap($size, $size)
        $graphics = [System.Drawing.Graphics]::FromImage($bitmap)
        try {
            $graphics.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
            $graphics.PixelOffsetMode = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
            $graphics.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::HighQuality
            $graphics.DrawImage($source, 0, 0, $size, $size)

            $stream = New-Object System.IO.MemoryStream
            try {
                $bitmap.Save($stream, [System.Drawing.Imaging.ImageFormat]::Png)
                [void]$payloads.Add($stream.ToArray())
            }
            finally {
                $stream.Dispose()
            }
        }
        finally {
            $graphics.Dispose()
            $bitmap.Dispose()
        }
    }
}
finally {
    $source.Dispose()
}

$outDir = Split-Path -Parent $OutFile
if (-not (Test-Path $outDir)) {
    New-Item -ItemType Directory -Force -Path $outDir | Out-Null
}

$fileStream = [System.IO.File]::Create($OutFile)
$writer = New-Object System.IO.BinaryWriter($fileStream)
try {
    # ICONDIR
    $writer.Write([UInt16]0)
    $writer.Write([UInt16]1)
    $writer.Write([UInt16]$sizes.Count)

    $offset = 6 + (16 * $sizes.Count)
    for ($i = 0; $i -lt $sizes.Count; $i++) {
        $size = $sizes[$i]
        $data = $payloads[$i]

        # 0 means 256 in the ICONDIRENTRY width/height fields.
        $writer.Write([Byte]$(if ($size -ge 256) { 0 } else { $size }))
        $writer.Write([Byte]$(if ($size -ge 256) { 0 } else { $size }))
        $writer.Write([Byte]0)   # palette colours
        $writer.Write([Byte]0)   # reserved
        $writer.Write([UInt16]1) # colour planes
        $writer.Write([UInt16]32)
        $writer.Write([UInt32]$data.Length)
        $writer.Write([UInt32]$offset)

        $offset += $data.Length
    }

    foreach ($data in $payloads) {
        $writer.Write($data)
    }
}
finally {
    $writer.Dispose()
    $fileStream.Dispose()
}

Write-Host "Created $OutFile ($((Get-Item $OutFile).Length) bytes, $($sizes.Count) sizes)"
