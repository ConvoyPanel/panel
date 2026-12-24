import Axios from 'axios'

import { checkSessionAfter } from '@/lib/session-check.ts'
import { forgetSubmittedText } from '@/lib/typed-text.ts'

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

        return response
    },
    error => {
        checkSessionAfter(error)

        return Promise.reject(error)
    }
)

export default axios
