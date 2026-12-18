import { config } from './config';

export class ApiError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly fields: Record<string, string> = {}
  ) {
    super(message);
  }
}

export interface Page<T> {
  items: T[];
  total: number;
  totalPages: number;
}

async function request(path: string, init: RequestInit = {}): Promise<Response> {
  const response = await fetch(config.restRoot + path.replace(/^\//, ''), {
    ...init,
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      'X-WP-Nonce': config.nonce,
      ...(init.headers ?? {}),
    },
  });
  if (!response.ok) {
    let message = `Request failed (${response.status}).`;
    let fields: Record<string, string> = {};
    try {
      const body = (await response.json()) as { message?: string; data?: { fields?: Record<string, string> } };
      message = body.message ?? message;
      fields = body.data?.fields ?? {};
    } catch {
      // Body was not JSON; keep the generic message.
    }
    throw new ApiError(message, response.status, fields);
  }
  return response;
}

export async function get<T>(path: string): Promise<T> {
  return (await (await request(path)).json()) as T;
}

export async function getPage<T>(path: string): Promise<Page<T>> {
  const response = await request(path);
  return {
    items: (await response.json()) as T[],
    total: Number(response.headers.get('X-WP-Total') ?? 0),
    totalPages: Number(response.headers.get('X-WP-TotalPages') ?? 1),
  };
}

export async function send<T>(method: 'POST' | 'PUT' | 'PATCH' | 'DELETE', path: string, body?: unknown): Promise<T> {
  const response = await request(path, { method, body: body === undefined ? undefined : JSON.stringify(body) });
  return (await response.json()) as T;
}
