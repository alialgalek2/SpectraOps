package com.algaletech.spectraops.commander.ui.screens

import android.Manifest
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Bundle
import android.provider.OpenableColumns
import android.speech.RecognitionListener
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import android.speech.tts.TextToSpeech
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material.icons.automirrored.filled.VolumeUp
import androidx.compose.material.icons.filled.AttachFile
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Mic
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.scale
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
    var isListening by remember { mutableStateOf(false) }
    var speakReply by remember { mutableStateOf(false) }
    var activeBrain by remember { mutableStateOf(store.activeBrain) }
    var brainMenu by remember { mutableStateOf(false) }
    var attachedFile by remember { mutableStateOf<Pair<String, Uri>?>(null) }
    val messages = remember { mutableStateListOf<UiMsg>() }
    val lastTools = messages.lastOrNull { !it.isUser && it.tools.isNotEmpty() }?.tools ?: emptyList()

    val tts = remember {
        var inst: TextToSpeech? = null
        inst = TextToSpeech(context) { status ->
            if (status == TextToSpeech.SUCCESS) {
                inst?.language = Locale.UK
                inst?.setSpeechRate(1.03f)
                inst?.setPitch(1.0f)
                val ukVoice = inst?.voices
                    ?.filter { it.locale.language == "en" && it.locale.country.equals("GB", ignoreCase = true) }
                    ?.maxByOrNull { it.quality }
                if (ukVoice != null) inst?.voice = ukVoice
            }
        }
        inst
    }
    DisposableEffect(Unit) { onDispose { tts.shutdown() } }

    fun sendCommand(text: String) {
        val msg = text.trim()
        val pendingDoc = attachedFile
        if ((msg.isEmpty() && pendingDoc == null) || busy) return
        val displayMsg = if (pendingDoc != null) {
            "[Attached: ${pendingDoc.first}] ${msg.ifBlank { "Learn these rules into Active Memory Bank." }}"
        } else msg
        messages.add(UiMsg(isUser = true, text = displayMsg))
        input = ""
        attachedFile = null
        scope.launch {
            busy = true
            try {
                val res = if (pendingDoc != null) {
                    val uri = pendingDoc.second
                    val mime = context.contentResolver.getType(uri) ?: "application/octet-stream"
                    val bytes = context.contentResolver.openInputStream(uri)?.use { it.readBytes() }
                        ?: throw IllegalStateException("Cannot read selected file.")
                    api.uploadDocumentAndLearn(pendingDoc.first, mime, bytes, msg, sessionId)
                } else {
                    api.chat(msg, sessionId)
                }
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
    val docPickerLauncher = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { uri ->
        if (uri != null) {
            var name = "document"
            context.contentResolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { c ->
                if (c.moveToFirst()) name = c.getString(0) ?: name
            }
            attachedFile = name to uri
        }
    }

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
                isListening = false
                val spoken = results?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)?.firstOrNull()
                if (!spoken.isNullOrBlank()) sendCommand(spoken)
                rec.destroy()
            }
            override fun onError(error: Int) { isListening = false; rec.destroy() }
            override fun onReadyForSpeech(params: Bundle?) { isListening = true }
            override fun onBeginningOfSpeech() {}
            override fun onRmsChanged(rmsdB: Float) {}
            override fun onBufferReceived(buffer: ByteArray?) {}
            override fun onEndOfSpeech() { isListening = false }
            override fun onPartialResults(partialResults: Bundle?) {}
            override fun onEvent(eventType: Int, params: Bundle?) {}
        })
        isListening = true
        rec.startListening(intent)
    }

    var brains by remember {
        mutableStateOf(
            listOf(
                "auto" to "Auto (Smart Router)",
                "openai/gpt-oss-120b" to "GPT-OSS 120B",
                "qwen/qwen3.8-27b" to "Qwen 3.8 27B",
                "openai/gpt-oss-20b" to "GPT-OSS 20B",
                "openrouter/google/gemma-4-27b-it:free" to "Gemma 4 27B (Free)"
            )
        )
    }
    LaunchedEffect(Unit) {
        runCatching { api.getModule("models") }.onSuccess { res ->
            val arr = res.optJSONArray("items")
            if (arr != null && arr.length() > 0) {
                val dyn = mutableListOf("auto" to "Auto (Smart Router)")
                for (i in 0 until arr.length()) {
                    val m = arr.optJSONObject(i) ?: continue
                    if (m.optInt("is_enabled", 1) == 1) {
                        dyn.add(m.optString("model_key") to "${m.optString("display_name")} · ${m.optString("tier")}")
                    }
                }
                brains = dyn
            }
            val srvBrain = res.optString("active_brain")
            if (srvBrain.isNotBlank()) activeBrain = srvBrain
        }
    }

    Column(modifier = Modifier.fillMaxSize().padding(12.dp)) {
        // Jarvis HUD Status Header
        Row(
            modifier = Modifier.fillMaxWidth().padding(bottom = 6.dp),
            horizontalArrangement = Arrangement.SpaceBetween,
            verticalAlignment = Alignment.CenterVertically
        ) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                Box(modifier = Modifier.size(8.dp).background(SpectraColors.Emerald, CircleShape))
                Text("FRIDAY ONLINE", style = MaterialTheme.typography.labelSmall, color = SpectraColors.Emerald)
            }
            Text(
                if (isListening) "Listening…" else if (busy) "Executing…" else "Standby",
                style = MaterialTheme.typography.labelSmall,
                color = if (isListening) SpectraColors.Rose else SpectraColors.Cyan
            )
        }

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
                leadingIcon = { Icon(Icons.AutoMirrored.Filled.VolumeUp, contentDescription = null, modifier = Modifier.size(16.dp)) }
            )
        }

        if (lastTools.isNotEmpty()) {
            Text(
                "Active Tools: ${lastTools.joinToString(" · ")}",
                style = MaterialTheme.typography.labelSmall,
                color = SpectraColors.Emerald,
                modifier = Modifier.padding(bottom = 4.dp)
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
                            if (m.isUser) "Ali (GM)" else "Friday",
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

        val pulseScale = if (isListening) {
            val inf = rememberInfiniteTransition(label = "mic_pulse")
            inf.animateFloat(
                initialValue = 1.0f,
                targetValue = 1.28f,
                animationSpec = infiniteRepeatable(tween(550), RepeatMode.Reverse),
                label = "mic_scale"
            ).value
        } else 1.0f

        if (attachedFile != null) {
            InputChip(
                selected = true,
                onClick = { attachedFile = null },
                label = { Text("Attached: ${attachedFile!!.first}") },
                trailingIcon = { Icon(Icons.Default.Close, contentDescription = "Remove", modifier = Modifier.size(16.dp)) },
                modifier = Modifier.padding(top = 4.dp)
            )
        }
        Row(
            modifier = Modifier.fillMaxWidth().padding(top = 8.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            IconButton(
                onClick = {
                    docPickerLauncher.launch(arrayOf(
                        "application/pdf",
                        "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
                        "text/plain",
                        "text/markdown",
                        "text/csv",
                        "application/json"
                    ))
                }
            ) {
                Icon(Icons.Default.AttachFile, contentDescription = "Attach Document", tint = SpectraColors.Cyan)
            }
            OutlinedTextField(
                value = input,
                onValueChange = { input = it },
                placeholder = { Text(if (isListening) "Listening (EN/AR)…" else "Ask Friday or attach doc…") },
                singleLine = true,
                modifier = Modifier.weight(1f)
            )
            IconButton(
                onClick = { startVoiceInput() },
                modifier = Modifier.scale(pulseScale)
            ) {
                Icon(
                    Icons.Default.Mic,
                    contentDescription = "Voice Command",
                    tint = if (isListening) SpectraColors.Rose else SpectraColors.Cyan
                )
            }
            FilledIconButton(onClick = { sendCommand(input) }, enabled = !busy && (input.isNotBlank() || attachedFile != null)) {
                Icon(Icons.AutoMirrored.Filled.Send, contentDescription = "Send")
            }
        }
    }
}
