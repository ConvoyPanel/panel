import Axios from 'axios'

import { checkSessionAfter } from '@/lib/session-check.ts'
import { forgetSubmittedText } from '@/lib/typed-text.ts'
import { fromWire } from '@/lib/wire.ts'

declare module 'axios' {
    interface AxiosRequestConfig {
        /** For an answer whose names are data: keep them as the server sent them. */
        keepNames?: boolean
    }
}

const axios = Axios.create({
    withCredentials: true,
    headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
    },
})

axios.interceptors.response.use(
    response => {
        if (response.config.method !== 'get') forgetSubmittedText()
        if (!response.config.keepNames) response.data = fromWire(response.data)

        return response
    },
    error => {
        if (error.response) error.response.data = fromWire(error.response.data)

        checkSessionAfter(error)

        return Promise.reject(error)
    }
)

export default axios
