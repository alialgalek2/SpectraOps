package com.algaletech.spectraops.commander.ui.screens

import android.Manifest
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Bundle
import android.speech.RecognitionListener
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import android.speech.tts.TextToSpeech
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Mic
import androidx.compose.material.icons.filled.Send
import androidx.compose.material.icons.filled.VolumeUp
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import androidx.core.content.ContextCompat
import com.algaletech.spectraops.commander.data.SpectraApiClient
import com.algaletech.spectraops.commander.data.TokenStore
import com.algaletech.spectraops.commander.ui.theme.SpectraColors
import kotlinx.coroutines.launch
import java.util.Locale

data class UiMsg(
    val isUser: Boolean,
    val text: String,
    val tools: List<String> = emptyList(),
    val pendingTool: String? = null,
    val pendingArgsJson: String? = null,
    val pendingSummary: String? = null
)

@Composable
fun CommanderScreen(
    store: TokenStore,
    api: SpectraApiClient,
    initialPrompt: String? = null,
    onPromptConsumed: () -> Unit = {}
) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    var input by remember { mutableStateOf("") }
    var sessionId by remember { mutableIntStateOf(0) }
    var busy by remember { mutableStateOf(false) }
    var speakReply by remember { mutableStateOf(false) }
    var activeBrain by remember { mutableStateOf(store.activeBrain) }
    var brainMenu by remember { mutableStateOf(false) }
    val messages = remember { mutableStateListOf<UiMsg>() }

    val tts = remember {
        var inst: TextToSpeech? = null
        inst = TextToSpeech(context) { status ->
            if (status == TextToSpeech.SUCCESS) inst?.language = Locale.US
        }
        inst
    }
    DisposableEffect(Unit) { onDispose { tts.shutdown() } }

    fun sendCommand(text: String) {
        val msg = text.trim()
        if (msg.isEmpty() || busy) return
        messages.add(UiMsg(isUser = true, text = msg))
        input = ""
        scope.launch {
            busy = true
            try {
                val res = api.chat(msg, sessionId)
                sessionId = res.sessionId
                messages.add(
                    UiMsg(
                        isUser = false,
                        text = res.reply,
                        tools = res.tools,
                        pendingTool = res.pendingTool,
                        pendingArgsJson = res.pendingArgsJson,
                        pendingSummary = res.pendingSummary
                    )
                )
                if (speakReply && res.speechText.isNotBlank()) {
                    tts.speak(res.speechText, TextToSpeech.QUEUE_FLUSH, null, "cmd_reply")
                }
            } catch (e: Throwable) {
                messages.add(UiMsg(isUser = false, text = "Error: ${e.message}"))
            } finally {
                busy = false
            }
        }
    }

    LaunchedEffect(initialPrompt) {
        if (!initialPrompt.isNullOrBlank()) {
            sendCommand(initialPrompt)
            onPromptConsumed()
        }
    }

    val audioPermLauncher = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { }

    fun startVoiceInput() {
        val granted = ContextCompat.checkSelfPermission(context, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED
        if (!granted) {
            audioPermLauncher.launch(Manifest.permission.RECORD_AUDIO)
            return
        }
        val rec = SpeechRecognizer.createSpeechRecognizer(context)
        val intent = Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH).apply {
            putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM)
            putExtra(RecognizerIntent.EXTRA_LANGUAGE, "en-US")
        }
        rec.setRecognitionListener(object : RecognitionListener {
            override fun onResults(results: Bundle?) {
                val spoken = results?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)?.firstOrNull()
                if (!spoken.isNullOrBlank()) sendCommand(spoken)
                rec.destroy()
            }
            override fun onError(error: Int) { rec.destroy() }
            override fun onReadyForSpeech(params: Bundle?) {}
            override fun onBeginningOfSpeech() {}
            override fun onRmsChanged(rmsdB: Float) {}
            override fun onBufferReceived(buffer: ByteArray?) {}
            override fun onEndOfSpeech() {}
            override fun onPartialResults(partialResults: Bundle?) {}
            override fun onEvent(eventType: Int, params: Bundle?) {}
        })
        rec.startListening(intent)
    }

    val brains = listOf(
        "openai/gpt-oss-120b" to "GPT-OSS 120B",
        "qwen/qwen3.8-27b" to "Qwen 3.8 27B",
        "openai/gpt-oss-20b" to "GPT-OSS 20B",
        "openrouter/google/gemma-4-27b-it:free" to "Gemma 4 27B (Free)"
    )

    Column(modifier = Modifier.fillMaxSize().padding(12.dp)) {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.SpaceBetween,
            verticalAlignment = Alignment.CenterVertically
        ) {
            Box {
                AssistChip(
                    onClick = { brainMenu = true },
                    label = { Text(brains.find { it.first == activeBrain }?.second ?: activeBrain, color = SpectraColors.Cyan) }
                )
                DropdownMenu(expanded = brainMenu, onDismissRequest = { brainMenu = false }) {
                    brains.forEach { (id, label) ->
                        DropdownMenuItem(
                            text = { Text(label) },
                            onClick = {
                                brainMenu = false
                                scope.launch {
                                    runCatching { api.switchBrain(id); activeBrain = id }
                                }
                            }
                        )
                    }
                }
            }
            FilterChip(
                selected = speakReply,
                onClick = { speakReply = !speakReply },
                label = { Text(if (speakReply) "TTS On" else "TTS Off") },
                leadingIcon = { Icon(Icons.Default.VolumeUp, contentDescription = null, modifier = Modifier.size(16.dp)) }
            )
        }

        Row(
            modifier = Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()).padding(vertical = 6.dp),
            horizontalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            listOf(
                "Morning Command" to "Run the morning-command routine and summarize.",
                "Fleet Health" to "Run a System & Fleet Health Check.",
                "Security Patrol" to "Run the full-security-patrol routine.",
                "Pending Approvals" to "List pending approvals."
            ).forEach { (label, prompt) ->
                SuggestionChip(onClick = { sendCommand(prompt) }, label = { Text(label) })
            }
        }

        LazyColumn(
            modifier = Modifier.weight(1f).fillMaxWidth(),
            verticalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            items(messages) { m ->
                Card(
                    colors = CardDefaults.cardColors(
                        containerColor = if (m.isUser) SpectraColors.SlateElevated else SpectraColors.SlateSurface
                    ),
                    modifier = Modifier.fillMaxWidth()
                ) {
                    Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                        Text(
                            if (m.isUser) "Ali (CEO)" else "Executive Commander",
                            style = MaterialTheme.typography.labelSmall,
                            color = if (m.isUser) SpectraColors.Cyan else SpectraColors.Emerald
                        )
                        if (m.tools.isNotEmpty()) {
                            Text("Tools: ${m.tools.joinToString(", ")}", style = MaterialTheme.typography.labelSmall, color = SpectraColors.TextMuted)
                        }
                        Text(m.text, color = SpectraColors.TextPrimary)
                        if (m.pendingTool != null) {
                            Card(colors = CardDefaults.cardColors(containerColor = SpectraColors.NavyBg)) {
                                Column(modifier = Modifier.padding(10.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                                    Text("Confirm: ${m.pendingTool}", color = SpectraColors.Amber, style = MaterialTheme.typography.labelMedium)
                                    Text(m.pendingSummary.orEmpty(), color = SpectraColors.TextMuted, style = MaterialTheme.typography.bodySmall)
                                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                        Button(onClick = {
                                            scope.launch {
                                                runCatching {
                                                    api.confirm(sessionId, m.pendingTool, m.pendingArgsJson ?: "{}")
                                                    messages.add(UiMsg(false, "Confirmed & executed ${m.pendingTool}."))
                                                }.onFailure { messages.add(UiMsg(false, "Confirm error: ${it.message}")) }
                                            }
                                        }) { Text("Confirm") }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        Row(
            modifier = Modifier.fillMaxWidth().padding(top = 8.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            OutlinedTextField(
                value = input,
                onValueChange = { input = it },
                placeholder = { Text("Command in EN or AR…") },
                singleLine = true,
                modifier = Modifier.weight(1f)
            )
            IconButton(onClick = { startVoiceInput() }) {
                Icon(Icons.Default.Mic, contentDescription = "Voice Command", tint = SpectraColors.Cyan)
            }
            FilledIconButton(onClick = { sendCommand(input) }, enabled = !busy && input.isNotBlank()) {
                Icon(Icons.Default.Send, contentDescription = "Send")
            }
        }
    }
}
