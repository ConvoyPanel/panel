import {
    type IdentityStatus,
    confirmIdentity,
    getPasskeyAuthenticationOptions,
} from '@/features/auth/identity/api.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { useLingui } from '@lingui/react/macro'
import { startAuthentication } from '@simplewebauthn/browser'
import {
    AuthenticationResponseJSON,
    PublicKeyCredentialRequestOptionsJSON,
} from '@simplewebauthn/browser'
import { useState } from 'react'

const usePasskeyConfirmation = () => {
    const { t } = useLingui()
    const [loading, setLoading] = useState(false)
    // Returns the confirmation status so the caller can seed it, exactly as the
    // password branch does.
    const confirm = async (): Promise<IdentityStatus> => {
        setLoading(true)
        let optionsJSON: PublicKeyCredentialRequestOptionsJSON
        try {
            optionsJSON = await getPasskeyAuthenticationOptions()
        } catch (e) {
            setLoading(false)

            throw Error(
                getApiErrorMessage(e, t`Couldn't start the passkey check`)
            )
        }

        let authResponse: AuthenticationResponseJSON
        try {
            authResponse = await startAuthentication({ optionsJSON })
        } catch (e) {
            setLoading(false)

            throw Error(t`Authentication failed`)
        }

        let status: IdentityStatus
        try {
            status = await confirmIdentity({ passkey: authResponse })
        } catch (e) {
            setLoading(false)

            // The server distinguishes an unrecognized passkey from one that
            // belongs to another account; don't flatten that back to one string.
            throw Error(getApiErrorMessage(e, t`Invalid passkey. Try again.`))
        }

        setLoading(false)

        return status
    }

    return { loading, confirm }
}

export default usePasskeyConfirmation
