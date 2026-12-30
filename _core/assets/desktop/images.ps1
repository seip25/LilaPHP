# Draws the icons of a desktop app: from its icon, or its initial on a blue tile. Values come from LILA_* variables.
Add-Type -AssemblyName System.Drawing
$source = $null
if ($env:LILA_ICON) {
    if ($env:LILA_ICON -like '*.ico') { $source = (New-Object System.Drawing.Icon($env:LILA_ICON, 256, 256)).ToBitmap() }
    else { $source = [System.Drawing.Image]::FromFile($env:LILA_ICON) }
}
function New-Tile([int]$side) {
    $bitmap = New-Object System.Drawing.Bitmap($side, $side, [System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
    $g = [System.Drawing.Graphics]::FromImage($bitmap)
    $g.SmoothingMode = 'AntiAlias'
    $g.InterpolationMode = 'HighQualityBicubic'
    $g.PixelOffsetMode = 'HighQuality'
    $g.TextRenderingHint = 'AntiAliasGridFit'
    if ($source) {
        # The big tile leaves a margin around the logo; the small ones fill it.
        $room = $side
        if ($side -eq 150) { $room = 100 }
        $scale = [Math]::Min($room / $source.Width, $room / $source.Height)
        $w = $source.Width * $scale
        $h = $source.Height * $scale
        $g.DrawImage($source, [single](($side - $w) / 2), [single](($side - $h) / 2), [single]$w, [single]$h)
    }
    else {
        $area = New-Object System.Drawing.Rectangle(0, 0, $side, $side)
        $brush = New-Object System.Drawing.Drawing2D.LinearGradientBrush($area, [System.Drawing.Color]::FromArgb(92, 141, 255), [System.Drawing.Color]::FromArgb(38, 82, 196), 60)
        $g.FillRectangle($brush, $area)
        $font = New-Object System.Drawing.Font('Segoe UI', [single]($side * 0.56), [System.Drawing.FontStyle]::Bold, [System.Drawing.GraphicsUnit]::Pixel)
        $format = New-Object System.Drawing.StringFormat
        $format.Alignment = 'Center'
        $format.LineAlignment = 'Center'
        $g.DrawString($env:LILA_LETTER, $font, [System.Drawing.Brushes]::White, (New-Object System.Drawing.RectangleF(0, 0, $side, $side)), $format)
    }
    $g.Dispose()
    $bitmap
}
function Get-Png([int]$side) {
    $tile = New-Tile $side
    $stream = New-Object System.IO.MemoryStream
    $tile.Save($stream, [System.Drawing.Imaging.ImageFormat]::Png)
    $tile.Dispose()
    , $stream.ToArray()
}
foreach ($entry in $env:LILA_FILES -split ';') {
    $file, $side = $entry -split '='
    $path = Join-Path $env:LILA_DIR $file
    if ([int]$side -gt 0) {
        [System.IO.File]::WriteAllBytes($path, (Get-Png ([int]$side)))
        continue
    }
    # .ico: a small header, one entry per size and the PNG images.
    $sizes = 16, 24, 32, 48, 64, 256
    $images = @()
    foreach ($s in $sizes) { $images += , (Get-Png $s) }
    $out = New-Object System.IO.MemoryStream
    $writer = New-Object System.IO.BinaryWriter($out)
    $writer.Write([uint16]0); $writer.Write([uint16]1); $writer.Write([uint16]$sizes.Count)
    $offset = 6 + 16 * $sizes.Count
    for ($i = 0; $i -lt $sizes.Count; $i++) {
        $byte = [byte]($sizes[$i] % 256)
        $writer.Write($byte); $writer.Write($byte); $writer.Write([byte]0); $writer.Write([byte]0)
        $writer.Write([uint16]1); $writer.Write([uint16]32)
        $writer.Write([uint32]$images[$i].Length); $writer.Write([uint32]$offset)
        $offset += $images[$i].Length
    }
    foreach ($image in $images) { $writer.Write([byte[]]$image) }
    $writer.Flush()
    [System.IO.File]::WriteAllBytes($path, $out.ToArray())
}
