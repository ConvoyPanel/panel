import { currentUserQueries, logout } from '@/features/auth/api.ts'
import { identityQueries } from '@/features/auth/identity/api.ts'
import { useQueryClient } from '@tanstack/react-query'
import { useNavigate } from '@tanstack/react-router'

const useSignOut = () => {
    const queryClient = useQueryClient()
    const navigate = useNavigate()

    return async () => {
        await logout()
        // Identity confirmation lives in the session the logout just destroyed;
        // drop the cached answer with the rest of the session's state.
        queryClient.removeQueries({ queryKey: identityQueries.all() })
        queryClient.removeQueries({ queryKey: currentUserQueries.all() })
        await navigate({ to: '/auth/login' })
    }
}

export default useSignOut
