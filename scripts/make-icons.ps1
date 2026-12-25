<#
.SYNOPSIS
    Produces the wordpress.org plugin icons from the source artwork.

.DESCRIPTION
    The source is a square PNG with an opaque near-white background behind a
    rounded-square icon. Left as is, that white square shows as a box wherever the
    icon sits on anything other than white — the plugin card in dark mode, the
    site, a dark banner.

    So the background is made transparent first: a flood fill from the four
    corners, following light pixels inward and fading the alpha across the
    anti-aliased edge rather than cutting it hard. The fill only reaches pixels
    connected to a corner, so the light areas *inside* the artwork (the
    calculator body, the percent badge) are untouched.

    Then the transparent master is resized to the sizes wordpress.org asks for.

.PARAMETER Source
    The artwork. Defaults to the file in the shared icon folder.

.EXAMPLE
    .\scripts\make-icons.ps1
#>
[CmdletBinding()]
param(
    [string]$Source = 'Z:\_ClaudREPO\Icone  nuove\WP-2.png',

    [string]$OutputDir = (Join-Path (Split-Path -Parent $PSScriptRoot) 'assets')
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path $Source)) { throw "Source artwork not found: $Source" }
if (-not (Test-Path $OutputDir)) { New-Item -ItemType Directory $OutputDir | Out-Null }

Add-Type -AssemblyName System.Drawing

Add-Type -ReferencedAssemblies System.Drawing -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Imaging;
using System.Drawing.Drawing2D;

public static class IconTool
{
    // Pixels at least this bright are candidates for the background.
    private const int LightFloor = 200;
    // Pixels at least this bright are background outright.
    private const int LightCeiling = 250;

    public static Bitmap ClearBackground(string path)
    {
        using (Bitmap source = new Bitmap(path))
        {
            int w = source.Width, h = source.Height;
            Bitmap output = new Bitmap(w, h, PixelFormat.Format32bppArgb);

            using (Graphics g = Graphics.FromImage(output))
            {
                g.DrawImage(source, 0, 0, w, h);
            }

            bool[] seen = new bool[w * h];
            Queue<int> queue = new Queue<int>();

            int[] corners = { 0, w - 1, (h - 1) * w, h * w - 1 };
            foreach (int c in corners)
            {
                if (!seen[c]) { seen[c] = true; queue.Enqueue(c); }
            }

            while (queue.Count > 0)
            {
                int index = queue.Dequeue();
                int x = index % w, y = index / w;

                Color c = output.GetPixel(x, y);
                int luminance = (c.R * 299 + c.G * 587 + c.B * 114) / 1000;

                if (luminance < LightFloor) { continue; }

                // Fade across the anti-aliased edge instead of cutting it.
                int alpha = luminance >= LightCeiling
                    ? 0
                    : 255 - ((luminance - LightFloor) * 255 / (LightCeiling - LightFloor));

                output.SetPixel(x, y, Color.FromArgb(alpha, c.R, c.G, c.B));

                for (int dy = -1; dy <= 1; dy++)
                {
                    for (int dx = -1; dx <= 1; dx++)
                    {
                        int nx = x + dx, ny = y + dy;
                        if (nx < 0 || ny < 0 || nx >= w || ny >= h) { continue; }

                        int n = ny * w + nx;
                        if (seen[n]) { continue; }

                        seen[n] = true;
                        queue.Enqueue(n);
                    }
                }
            }

            return output;
        }
    }

    public static void SaveResized(Bitmap source, int size, string path)
    {
        using (Bitmap output = new Bitmap(size, size, PixelFormat.Format32bppArgb))
        {
            using (Graphics g = Graphics.FromImage(output))
            {
                g.CompositingMode = CompositingMode.SourceCopy;
                g.CompositingQuality = CompositingQuality.HighQuality;
                g.InterpolationMode = InterpolationMode.HighQualityBicubic;
                g.SmoothingMode = SmoothingMode.HighQuality;
                g.PixelOffsetMode = PixelOffsetMode.HighQuality;
                g.DrawImage(source, 0, 0, size, size);
            }

            output.Save(path, ImageFormat.Png);
        }
    }
}
'@

Write-Host "Reading $Source ..." -ForegroundColor Cyan
$master = [IconTool]::ClearBackground($Source)
Write-Host "Background cleared: $($master.Width) x $($master.Height), 32bpp with alpha" -ForegroundColor Green

$masterPath = Join-Path $OutputDir 'icon-source.png'
$master.Save($masterPath, [System.Drawing.Imaging.ImageFormat]::Png)
Write-Host "  wrote $masterPath"

foreach ($size in 256, 128) {
    $path = Join-Path $OutputDir "icon-${size}x${size}.png"
    [IconTool]::SaveResized($master, $size, $path)
    Write-Host "  wrote $path"
}

$master.Dispose()

Write-Host ""
Write-Host "Still missing, and not generated here: banner-772x250.png and" -ForegroundColor Yellow
Write-Host "banner-1544x500.png. A banner is a composition, not a resize -- it" -ForegroundColor Yellow
Write-Host "needs the icon, the product name and space around them, laid out by" -ForegroundColor Yellow
Write-Host "someone designing rather than by a script." -ForegroundColor Yellow
