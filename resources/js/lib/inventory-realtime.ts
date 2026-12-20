import { router } from '@inertiajs/react';
import { useEffect } from 'react';

import { loadEcho } from '@/lib/realtime';

export function useInventoryRealtime(familyId?: number) {
    useEffect(() => {
        if (!familyId) return;
        const channel = `family.${familyId}.inventory`;
        let left = false;
        void loadEcho().then((echo) => {
            if (left || !echo) return;
            echo.private(channel).listen('.InventoryChanged', () => router.reload());
        });
        return () => {
            left = true;
            window.Echo?.leave(channel);
        };
    }, [familyId]);
}
