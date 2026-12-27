import { describe, it, expect } from 'vitest';
import { formatApiError } from '@/Utils/apiError';

describe('formatApiError', () => {
    it('flattens nested Laravel error.details object', () => {
        const error = {
            response: {
                data: {
                    error: {
                        message: 'Validation failed',
                        details: {
                            nominal: ['Nominal tidak valid.'],
                            uraian: ['Uraian wajib diisi.', 'Minimal 3 karakter.'],
                        },
                    },
                },
            },
        };

        expect(formatApiError(error)).toBe('Nominal tidak valid. Uraian wajib diisi. Minimal 3 karakter.');
    });

    it('flattens top-level Laravel errors object', () => {
        const error = {
            response: {
                data: {
                    errors: {
                        username: ['Username sudah digunakan.'],
                    },
                },
            },
        };

        expect(formatApiError(error)).toBe('Username sudah digunakan.');
    });

    it('falls back to error.message, response message, error instance message, then default fallback', () => {
        expect(formatApiError({ response: { data: { error: { message: 'Ditolak' } } } })).toBe('Ditolak');
        expect(formatApiError({ response: { data: { message: 'Pesan server' } } })).toBe('Pesan server');
        expect(formatApiError(new Error('Network Error'))).toBe('Network Error');
        expect(formatApiError({}, 'Gagal memuat.')).toBe('Gagal memuat.');
    });
});
