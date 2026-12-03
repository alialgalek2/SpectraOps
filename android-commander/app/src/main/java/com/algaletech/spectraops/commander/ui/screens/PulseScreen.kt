package com.algaletech.spectraops.commander.ui.screens

import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import com.algaletech.spectraops.commander.data.SpectraApiClient
import com.algaletech.spectraops.commander.ui.theme.SpectraColors
import kotlinx.coroutines.launch
import org.json.JSONObject

@Composable
fun PulseScreen(api: SpectraApiClient, onUnpair: () -> Unit) {
    val scope = rememberCoroutineScope()
    var pulse by remember { mutableStateOf<JSONObject?>(null) }
    var loading by remember { mutableStateOf(true) }
    var statusMsg by remember { mutableStateOf<String?>(null) }

    fun refresh() {
        scope.launch {
            loading = true
            runCatching { api.getPulse() }
                .onSuccess { pulse = it.optJSONObject("pulse") }
                .onFailure { statusMsg = it.message }
            loading = false
        }
    }

    LaunchedEffect(Unit) { refresh() }

    Column(modifier = Modifier.fillMaxSize().padding(14.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
            Text("Executive Pulse", style = MaterialTheme.typography.titleMedium, color = SpectraColors.Cyan)
            TextButton(onClick = { refresh() }) { Text("Refresh") }
        }
        if (loading) LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
        if (statusMsg != null) Text(statusMsg!!, color = SpectraColors.Amber)

        val p = pulse ?: JSONObject()
        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            KpiCard("Fleet Online", "${p.optInt("deployments_online")}/${p.optInt("deployments_total")}", Modifier.weight(1f))
            KpiCard("Approvals", "${p.optInt("pending_approvals")}", Modifier.weight(1f))
        }
        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            KpiCard("Open SDG", "${p.optDouble("open_sdg", 0.0).toLong()}", Modifier.weight(1f))
            KpiCard("Today Tokens", "${p.optInt("today_tokens")}", Modifier.weight(1f))
        }

        Button(
            onClick = {
                scope.launch {
                    runCatching { api.runRoutine("morning-command") }
                        .onSuccess { statusMsg = "Morning Command routine executed." }
                        .onFailure { statusMsg = "Error: ${it.message}" }
                }
            },
            modifier = Modifier.fillMaxWidth()
        ) {
            Text("Run Morning Command Routine")
        }

        Spacer(Modifier.weight(1f))
        OutlinedButton(onClick = onUnpair, modifier = Modifier.fillMaxWidth()) {
            Text("Unpair This Device", color = SpectraColors.Rose)
        }
    }
}

@Composable
private fun KpiCard(title: String, value: String, modifier: Modifier = Modifier) {
    Card(colors = CardDefaults.cardColors(containerColor = SpectraColors.SlateSurface), modifier = modifier) {
        Column(modifier = Modifier.padding(14.dp)) {
            Text(title, style = MaterialTheme.typography.labelSmall, color = SpectraColors.TextMuted)
            Spacer(Modifier.height(4.dp))
            Text(value, style = MaterialTheme.typography.headlineSmall, color = SpectraColors.Emerald)
        }
    }
}
