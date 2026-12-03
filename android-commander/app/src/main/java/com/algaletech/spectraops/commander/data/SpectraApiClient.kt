package com.algaletech.spectraops.commander.data

import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONArray
import org.json.JSONObject
import java.util.concurrent.TimeUnit

data class ChatReply(
    val sessionId: Int,
    val reply: String,
    val speechText: String,
    val tools: List<String>,
    val pendingTool: String?,
    val pendingArgsJson: String?,
    val pendingSummary: String?
)

data class ApprovalItem(
    val id: Int,
    val agentName: String,
    val actionType: String,
    val riskLevel: String,
    val recipient: String,
    val subject: String,
    val draft: String
)

data class MobileAlert(
    val id: Int,
    val severity: String,
    val category: String,
    val title: String,
    val body: String,
    val screen: String
)

class SpectraApiClient(private val store: TokenStore) {
    private val http = OkHttpClient.Builder()
        .connectTimeout(15, TimeUnit.SECONDS)
        .readTimeout(60, TimeUnit.SECONDS)
        .build()

    private val jsonMedia = "application/json; charset=utf-8".toMediaType()

    private suspend fun request(method: String, path: String, body: JSONObject? = null): JSONObject =
        withContext(Dispatchers.IO) {
            val base = store.hostUrl.trimEnd('/')
            val url = "$base/api/mobile/$path"
            val builder = Request.Builder()
                .url(url)
                .header("Authorization", "Bearer ${store.bearerToken}")
                .header("Accept", "application/json")

            if (method == "POST") {
                builder.post((body ?: JSONObject()).toString().toRequestBody(jsonMedia))
            } else {
                builder.get()
            }

            http.newCall(builder.build()).execute().use { resp ->
                val raw = resp.body?.string().orEmpty()
                val parsed = runCatching { JSONObject(raw) }.getOrElse { JSONObject() }
                if (!resp.isSuccessful || parsed.optString("status") == "error") {
                    val msg = parsed.optString("message").ifBlank { "HTTP ${resp.code}" }
                    throw IllegalStateException(msg)
                }
                parsed.optJSONObject("data") ?: JSONObject()
            }
        }

    suspend fun handshake(appVersion: String = "1.0.0"): JSONObject {
        val data = request("POST", "handshake", JSONObject().apply {
            put("app_version", appVersion)
            put("device_name", store.deviceName)
        })
        val brain = data.optString("active_brain")
        if (brain.isNotBlank()) store.activeBrain = brain
        return data
    }

    suspend fun getPulse(): JSONObject = request("GET", "pulse")

    suspend fun getCapabilities(): JSONObject = request("GET", "capabilities")

    suspend fun chat(message: String, sessionId: Int = 0): ChatReply {
        val data = request("POST", "chat", JSONObject().apply {
            put("message", message)
            if (sessionId > 0) put("session_id", sessionId)
        })
        val traceArr = data.optJSONArray("tool_trace") ?: JSONArray()
        val tools = buildList {
            for (i in 0 until traceArr.length()) {
                val t = traceArr.optJSONObject(i)?.optString("tool").orEmpty()
                if (t.isNotBlank()) add(t)
            }
        }
        val pending = data.optJSONObject("pending_action")
        return ChatReply(
            sessionId = data.optInt("session_id", sessionId),
            reply = data.optString("reply"),
            speechText = data.optString("speech_text", data.optString("reply")),
            tools = tools,
            pendingTool = pending?.optString("tool_name"),
            pendingArgsJson = pending?.optJSONObject("args")?.toString(),
            pendingSummary = pending?.optString("summary")
        )
    }

    suspend fun confirm(sessionId: Int, toolName: String, argsJson: String): JSONObject {
        val argsObj = runCatching { JSONObject(argsJson) }.getOrElse { JSONObject() }
        return request("POST", "confirm", JSONObject().apply {
            put("session_id", sessionId)
            put("tool_name", toolName)
            put("args", argsObj)
        })
    }

    suspend fun listApprovals(): List<ApprovalItem> {
        val data = request("GET", "approvals")
        val arr = data.optJSONArray("approvals") ?: JSONArray()
        return buildList {
            for (i in 0 until arr.length()) {
                val o = arr.optJSONObject(i) ?: continue
                add(
                    ApprovalItem(
                        id = o.optInt("id"),
                        agentName = o.optString("agent_name", o.optString("agent_slug")),
                        actionType = o.optString("action_type"),
                        riskLevel = o.optString("risk_level", "medium"),
                        recipient = o.optString("recipient_info"),
                        subject = o.optString("subject_summary"),
                        draft = o.optString("draft_content")
                    )
                )
            }
        }
    }

    suspend fun decideApproval(approvalId: Int, decision: String): JSONObject =
        request("POST", "approvals/decide", JSONObject().apply {
            put("approval_id", approvalId)
            put("decision", decision)
        })

    suspend fun switchBrain(model: String): JSONObject {
        val res = request("POST", "brain", JSONObject().apply { put("model", model) })
        store.activeBrain = model
        return res
    }

    suspend fun uploadDocumentAndLearn(
        fileName: String,
        mimeType: String,
        bytes: ByteArray,
        instruction: String = "",
        sessionId: Int = 0
    ): ChatReply = withContext(Dispatchers.IO) {
        val base = store.hostUrl.trimEnd('/')
        val url = "$base/api/mobile/files/upload"
        val body = MultipartBody.Builder()
            .setType(MultipartBody.FORM)
            .addFormDataPart("folder", "knowledge")
            .addFormDataPart("learn", "1")
            .addFormDataPart("instruction", instruction)
            .addFormDataPart("session_id", sessionId.toString())
            .addFormDataPart("file", fileName, bytes.toRequestBody(mimeType.toMediaType()))
            .build()
        val req = Request.Builder()
            .url(url)
            .header("Authorization", "Bearer ${store.bearerToken}")
            .post(body)
            .build()
        http.newCall(req).execute().use { resp ->
            val raw = resp.body?.string().orEmpty()
            val obj = runCatching { JSONObject(raw) }.getOrNull()
                ?: throw IllegalStateException("Invalid JSON (HTTP ${resp.code})")
            if (!resp.isSuccessful || obj.optString("status") == "error") {
                throw IllegalStateException(obj.optString("message", "HTTP ${resp.code}"))
            }
            val data = obj.optJSONObject("data") ?: JSONObject()
            ChatReply(
                sessionId = data.optInt("session_id", sessionId),
                reply = data.optString("reply", "Document uploaded and learned."),
                speechText = data.optString("speech_text", data.optString("reply", "")),
                tools = listOf("save_persistent_memory"),
                pendingTool = null,
                pendingArgsJson = null,
                pendingSummary = null
            )
        }
    }

    suspend fun runRoutine(slug: String): JSONObject =
        request("POST", "routine", JSONObject().apply { put("slug", slug) })

    suspend fun pollAlerts(sinceId: Int): List<MobileAlert> {
        val data = request("GET", "alerts/poll?since_id=$sinceId")
        val arr = data.optJSONArray("alerts") ?: JSONArray()
        return buildList {
            for (i in 0 until arr.length()) {
                val o = arr.optJSONObject(i) ?: continue
                add(
                    MobileAlert(
                        id = o.optInt("id"),
                        severity = o.optString("severity", "info"),
                        category = o.optString("category"),
                        title = o.optString("title"),
                        body = o.optString("body"),
                        screen = o.optString("deep_link_screen", "commander")
                    )
                )
            }
        }
    }

    suspend fun getModule(name: String): JSONObject =
        request("GET", "module?name=${java.net.URLEncoder.encode(name, "UTF-8")}")

    suspend fun deleteRecord(entity: String, id: Int): JSONObject =
        request("POST", "record/delete", JSONObject().apply {
            put("entity", entity)
            put("id", id)
        })

    suspend fun runModuleAction(action: String, payload: JSONObject = JSONObject()): JSONObject {
        payload.put("action", action)
        return request("POST", "module/action", payload)
    }
}
