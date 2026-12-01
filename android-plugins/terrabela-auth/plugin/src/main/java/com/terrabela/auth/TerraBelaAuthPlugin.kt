package com.terrabela.auth

import android.content.Intent
import android.util.Log
import androidx.credentials.CredentialManager
import androidx.credentials.CustomCredential
import androidx.credentials.GetCredentialRequest
import androidx.credentials.exceptions.GetCredentialCancellationException
import androidx.credentials.exceptions.GetCredentialException
import androidx.credentials.exceptions.NoCredentialException
import com.facebook.CallbackManager
import com.facebook.FacebookCallback
import com.facebook.FacebookException
import com.facebook.login.LoginManager
import com.facebook.login.LoginResult
import com.google.android.libraries.identity.googleid.GetSignInWithGoogleOption
import com.google.android.libraries.identity.googleid.GoogleIdTokenCredential
import com.google.android.libraries.identity.googleid.GoogleIdTokenParsingException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.launch
import org.godotengine.godot.Godot
import org.godotengine.godot.plugin.GodotPlugin
import org.godotengine.godot.plugin.SignalInfo
import org.godotengine.godot.plugin.UsedByGodot

/**
 * TBF-MVP-02: login com Google no Android pelo Credential Manager ("Fazer login com o Google").
 *
 * O jogo chama google_sign_in(serverClientId, nonce); o resultado volta no sinal
 * google_result(ok, idToken, error). O ID token é validado no servidor (assinatura, iss, aud = client ID Web,
 * exp e nonce); o app nunca usa o token para decidir nada sozinho e nunca o grava em log.
 * Erros devolvidos: "canceled", "no_credential", "unexpected_credential", "busy" ou o tipo do erro do Android.
 *
 * Facebook: facebook_login() abre o Login do Facebook (app do Facebook ou Custom Tab) pedindo só
 * public_profile; o resultado volta em facebook_result(ok, accessToken, error). O servidor valida o token
 * no Graph API (debug_token) com o App Secret, que nunca vem para o app. App ID e Client Token entram no
 * manifest pela exportação (addons/terrabela_auth/export_plugin.gd), com o registro automático de eventos
 * e a coleta do ID de publicidade desligados.
 */
class TerraBelaAuthPlugin(godot: Godot) : GodotPlugin(godot) {

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main)
    @Volatile private var busy = false
    @Volatile private var facebookBusy = false
    private var callbackManager: CallbackManager? = null

    override fun getPluginName(): String = "TerraBelaAuth"

    override fun getPluginSignals(): Set<SignalInfo> = setOf(
        SignalInfo("google_result", java.lang.Boolean::class.java, String::class.java, String::class.java),
        SignalInfo("facebook_result", java.lang.Boolean::class.java, String::class.java, String::class.java),
    )

    @UsedByGodot
    fun google_sign_in(serverClientId: String, nonce: String) {
        val act = activity
        if (act == null) {
            finish(false, "", "no_activity")
            return
        }
        if (busy) {
            finish(false, "", "busy")
            return
        }
        busy = true
        val option = GetSignInWithGoogleOption.Builder(serverClientId)
            .setNonce(nonce)
            .build()
        val request = GetCredentialRequest.Builder()
            .addCredentialOption(option)
            .build()
        scope.launch {
            try {
                val result = CredentialManager.create(act).getCredential(act, request)
                val credential = result.credential
                if (credential is CustomCredential && credential.type == GoogleIdTokenCredential.TYPE_GOOGLE_ID_TOKEN_CREDENTIAL) {
                    val google = GoogleIdTokenCredential.createFrom(credential.data)
                    finish(true, google.idToken, "")
                } else {
                    finish(false, "", "unexpected_credential")
                }
            } catch (e: GetCredentialCancellationException) {
                finish(false, "", "canceled")
            } catch (e: NoCredentialException) {
                finish(false, "", "no_credential")
            } catch (e: GetCredentialException) {
                Log.w(TAG, "Credential Manager: ${e.type}")
                finish(false, "", e.type)
            } catch (e: GoogleIdTokenParsingException) {
                Log.w(TAG, "Resposta do Google inválida")
                finish(false, "", "invalid_response")
            } catch (e: Exception) {
                Log.w(TAG, "Falha inesperada: ${e.javaClass.simpleName}")
                finish(false, "", e.javaClass.simpleName)
            }
        }
    }

    @UsedByGodot
    fun is_google_available(): Boolean = activity != null

    @UsedByGodot
    fun facebook_login() {
        val act = activity
        if (act == null) {
            finishFacebook(false, "", "no_activity")
            return
        }
        if (facebookBusy) {
            finishFacebook(false, "", "busy")
            return
        }
        facebookBusy = true
        act.runOnUiThread {
            try {
                val manager = callbackManager ?: CallbackManager.Factory.create().also { callbackManager = it }
                val login = LoginManager.getInstance()
                login.registerCallback(manager, object : FacebookCallback<LoginResult> {
                    override fun onSuccess(result: LoginResult) {
                        finishFacebook(true, result.accessToken.token, "")
                    }

                    override fun onCancel() {
                        finishFacebook(false, "", "canceled")
                    }

                    override fun onError(error: FacebookException) {
                        Log.w(TAG, "Facebook Login: ${error.javaClass.simpleName}")
                        finishFacebook(false, "", error.javaClass.simpleName)
                    }
                })
                login.logIn(act, listOf("public_profile"))
            } catch (e: Exception) {
                Log.w(TAG, "Facebook Login falhou: ${e.javaClass.simpleName}")
                finishFacebook(false, "", e.javaClass.simpleName)
            }
        }
    }

    /** O Login do Facebook devolve o resultado pelo onActivityResult da activity do Godot. */
    override fun onMainActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        callbackManager?.onActivityResult(requestCode, resultCode, data)
    }

    private fun finishFacebook(ok: Boolean, token: String, error: String) {
        facebookBusy = false
        runOnRenderThread { emitSignal("facebook_result", ok, token, error) }
    }

    private fun finish(ok: Boolean, token: String, error: String) {
        busy = false
        runOnRenderThread { emitSignal("google_result", ok, token, error) }
    }

    companion object {
        private const val TAG = "TerraBelaAuth"
    }
}
