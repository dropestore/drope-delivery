/**
 * DDD + número (até 11 dígitos) do que a pessoa digitou no campo de telefone.
 * Quem digita com o 55 do Brasil perde o 55, não o final do número (antes a
 * máscara cortava em 11 e gravava "+55 55 82993-1162"). DDD 55 sozinho tem
 * só 10 ou 11 dígitos, então continua valendo.
 */
export function brPhoneDigits(raw: string): string {
    let d = raw.replace(/\D/g, '').replace(/^0+/, '');
    if (d.length > 11 && d.startsWith('55')) d = d.slice(2);
    return d.slice(0, 11);
}
