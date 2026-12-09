import { useStoreActions, useStoreState } from 'easy-peasy';
import { useRef, useState } from 'react';
import http, { httpErrorToHuman } from '@/api/http';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/i18n/I18nProvider';

const UpdateAvatarForm = () => {
    const { t } = useTranslation();
    const user = useStoreState((state) => state.user.data);
    const updateUserData = useStoreActions((actions) => actions.user.updateUserData);
    const input = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');

    const save = async (file?: File) => {
        if (busy) return;
        setError('');
        setMessage('');
        if (file && (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 2 * 1024 * 1024)) {
            setError(t('ui.account.avatar.invalid'));
            return;
        }

        setBusy(true);
        try {
            const data = new FormData();
            if (file) data.append('avatar', file);
            const result = file
                ? await http.post('/api/client/account/avatar', data)
                : await http.delete('/api/client/account/avatar');
            updateUserData({ avatarUrl: result.data.avatar_url });
            setMessage(t(file ? 'ui.account.avatar.saved' : 'ui.account.avatar.removed'));
        } catch (err) {
            setError(httpErrorToHuman(err as Parameters<typeof httpErrorToHuman>[0]));
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className='flex flex-col gap-4'>
            <div className='flex items-center gap-4'>
                <div className='flex size-16 shrink-0 items-center justify-center overflow-hidden rounded-full bg-mocha-400 text-xl text-cream-100'>
                    {user?.avatarUrl ? (
                        <img src={user.avatarUrl} alt={t('ui.panel.user_avatar')} className='size-full object-cover' />
                    ) : (
                        user?.username?.slice(0, 1).toUpperCase()
                    )}
                </div>
                <div className='flex flex-col gap-2'>
                    <p className='text-sm text-zinc-400'>{t('ui.account.avatar.description')}</p>
                    <div className='flex flex-wrap gap-2'>
                        <Button
                            type='button'
                            variant='secondary'
                            size='sm'
                            disabled={busy}
                            onClick={() => input.current?.click()}
                        >
                            {t('ui.account.avatar.upload')}
                        </Button>
                        {user?.avatarUrl && (
                            <Button
                                type='button'
                                variant='secondary'
                                size='sm'
                                disabled={busy}
                                onClick={() => void save()}
                            >
                                {t('ui.account.avatar.remove')}
                            </Button>
                        )}
                    </div>
                </div>
            </div>
            <input
                ref={input}
                type='file'
                accept='image/jpeg,image/png,image/webp'
                className='hidden'
                onChange={(event) => {
                    const file = event.currentTarget.files?.[0];
                    event.currentTarget.value = '';
                    if (file) void save(file);
                }}
            />
            {error && (
                <p role='alert' className='text-sm text-red-400'>
                    {error}
                </p>
            )}
            {message && (
                <p role='status' className='text-sm text-zinc-300'>
                    {message}
                </p>
            )}
        </div>
    );
};

export default UpdateAvatarForm;
