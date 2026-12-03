package com.algaletech.spectraops.commander.ui.theme

import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.darkColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color

object SpectraColors {
    val NavyBg = Color(0xFF0B1F3A)
    val SlateSurface = Color(0xFF11294B)
    val SlateElevated = Color(0xFF16355E)
    val Emerald = Color(0xFF059669)
    val Cyan = Color(0xFF22D3EE)
    val Amber = Color(0xFFF0B93D)
    val Rose = Color(0xFFEF5F64)
    val TextPrimary = Color(0xFFE8EDF2)
    val TextMuted = Color(0xFF9DB1C7)
    val BorderLine = Color(0xFF1F3B61)
}

private val SpectraDarkScheme = darkColorScheme(
    primary = SpectraColors.Emerald,
    onPrimary = Color.White,
    secondary = SpectraColors.Cyan,
    onSecondary = SpectraColors.NavyBg,
    background = SpectraColors.NavyBg,
    onBackground = SpectraColors.TextPrimary,
    surface = SpectraColors.SlateSurface,
    onSurface = SpectraColors.TextPrimary,
    surfaceVariant = SpectraColors.SlateElevated,
    onSurfaceVariant = SpectraColors.TextMuted,
    error = SpectraColors.Rose,
    outline = SpectraColors.BorderLine
)

@Composable
fun SpectraOpsTheme(content: @Composable () -> Unit) {
    MaterialTheme(
        colorScheme = SpectraDarkScheme,
        content = content
    )
}
