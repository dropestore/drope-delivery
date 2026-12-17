/**
 * Ícones do menu, pelo nome (o menu vem do servidor, filtrável em PHP com
 * o filtro "drope_delivery_admin_nav"). Extensões registram ícones próprios
 * com DropeDelivery.extend({ icons: { MeuIcone } }).
 */
import {
    Activity, BarChart3, Bell, Bot, Boxes, Building2, ChefHat, CircleDollarSign, ClipboardList, Clock, CreditCard, Crown, FileClock,
    FileText, Gift, Globe, History, Key, Layers, LayoutDashboard, LayoutGrid, LayoutTemplate, ListOrdered, MapPin, Megaphone,
    MessageCircle, Package, Palette, Plug, Printer, Puzzle, QrCode, Receipt, Rocket, Settings, ShieldCheck, ShoppingBag, ShoppingCart,
    Smartphone, Sparkles, Star, Store, Tag, Ticket, Truck, UserCog, Users, Wallet, Warehouse, Webhook, Zap, Circle,
    CalendarClock, Contact, GalleryHorizontal, Map as MapIcon, Radar, Lock, Download, BookOpen,
    Coins, FerrisWheel, Stamp, Tags, TicketPercent, UserPlus,
    type LucideIcon,
} from 'lucide-react';

const icons: Record<string, LucideIcon> = {
    Activity, BarChart3, Bell, Bot, Boxes, Building2, ChefHat, CircleDollarSign, ClipboardList, Clock, CreditCard, Crown, FileClock,
    FileText, Gift, Globe, History, Key, Layers, LayoutDashboard, LayoutGrid, LayoutTemplate, ListOrdered, MapPin, Megaphone,
    MessageCircle, Package, Palette, Plug, Printer, Puzzle, QrCode, Receipt, Rocket, Settings, ShieldCheck, ShoppingBag, ShoppingCart,
    Smartphone, Sparkles, Star, Store, Tag, Ticket, Truck, UserCog, Users, Wallet, Warehouse, Webhook, Zap,
    CalendarClock, Contact, GalleryHorizontal, Map: MapIcon, Radar, Lock, Download, BookOpen,
    Coins, FerrisWheel, Stamp, Tags, TicketPercent, UserPlus,
};

export function registerIcons(map: Record<string, LucideIcon>) {
    Object.assign(icons, map);
}

export function getIcon(name: string | undefined | null): LucideIcon {
    return (name && icons[name]) || Circle;
}
