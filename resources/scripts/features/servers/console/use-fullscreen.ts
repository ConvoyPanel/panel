import { useEffect, useState } from 'react'

/**
 * Full screen for the whole page. `toggleFullscreen` is null where the browser
 * has none, which is every browser on an iPhone.
 */
const useFullscreen = () => {
    const [isFullscreen, setIsFullscreen] = useState(
        () => document.fullscreenElement !== null
    )

    useEffect(() => {
        const update = () =>
            setIsFullscreen(document.fullscreenElement !== null)
        document.addEventListener('fullscreenchange', update)

        return () => document.removeEventListener('fullscreenchange', update)
    }, [])

    const toggleFullscreen = () =>
        void (
            document.fullscreenElement
                ? document.exitFullscreen()
                : document.documentElement.requestFullscreen()
        ).catch(() => {})

    return {
        isFullscreen,
        toggleFullscreen: document.fullscreenEnabled ? toggleFullscreen : null,
    }
}

export default useFullscreen
