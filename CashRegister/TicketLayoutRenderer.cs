using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Text;
using System.Globalization;
using System.IO;
using System.Linq;

namespace CashRegister
{
    /// <summary>
    /// V2 字段版式 GDI 渲染（2026-11-18 小票模板 P0）。
    ///
    /// 与 PHP 预览 / ESC/POS 同源语义：
    ///   · fields 按 order 排序，on=0 隐藏；
    ///   · fontSize small/normal/large → 7.5/8.5/11 磅；
    ///   · align left/center/right；
    ///   · privacy 只对会员敏感字段生效，且服务端已脱敏的字段不二次掩码；
    ///   · 客单永不输出订单号/金额/支付（即使版式被注入）。
    ///
    /// 结构非法/图片启用但不可读 → 抛 <see cref="PrintPayloadInvalidException"/>，
    /// 调用方必须在 spool 之前校验（零出纸）。
    /// </summary>
    internal static class TicketLayoutRenderer
    {
        private static readonly HashSet<string> ItemFlagKeys = new(StringComparer.Ordinal)
        {
            "unitPrice", "qty", "subtotal", "itemNote", "itemNo",
            "itemNameOwnLine", "qtyUnit", "qtyBeforePrice", "comboDetail",
        };

        private static readonly HashSet<string> GuestForbidden = new(StringComparer.Ordinal)
        {
            "orderNo", "total", "discount", "couponDiscount", "earnPoints", "amountDue",
            "payment", "balance", "points", "refundTotal", "refundMethod",
            "rechargeAmount", "giftAmount", "giftPoints", "creditedAmount",
        };

        private static readonly HashSet<string> Sensitive = new(StringComparer.Ordinal)
        {
            "memberCardNo", "memberFaceNo", "memberName", "memberPhone", "receiverPhone",
        };

        /// <summary>打印前校验（含类型一致性）：任何结构/图片问题都必须零出纸。</summary>
        internal static void ValidateFor(ReceiptDto r)
        {
            Validate(r.Layout);
            if (r.Layout == null) return;
            string expected = TicketTypeForDoc(r.DocType);
            if (!string.IsNullOrWhiteSpace(r.Layout.Type)
                && !string.Equals(r.Layout.Type, expected, StringComparison.Ordinal))
            {
                throw new PrintPayloadInvalidException(
                    "E_TPL_LAYOUT_INVALID: layout.type=" + r.Layout.Type + " 与单据类型 " + expected + " 不一致");
            }
        }

        /// <summary>打印前校验：任何结构/图片问题都必须零出纸。</summary>
        internal static void Validate(TicketLayoutDto? layout)
        {
            if (layout == null) return;
            if (layout.LayoutVersion != 2)
                throw new PrintPayloadInvalidException("E_TPL_LAYOUT_INVALID: layoutVersion 必须为 2");
            if (layout.Fields == null || layout.Fields.Count == 0
                || !layout.Fields.Any(f => f != null && !string.IsNullOrWhiteSpace(f.K)))
                throw new PrintPayloadInvalidException("E_TPL_LAYOUT_INVALID: fields 为空");
            if (layout.Image != null && layout.Image.On != 0)
            {
                if (string.IsNullOrWhiteSpace(layout.Image.DataUrl))
                    throw new PrintPayloadInvalidException("E_TPL_IMAGE_INVALID: 图片启用但资源缺失");
                using var img = DecodeImage(layout.Image.DataUrl);
                if (img == null)
                    throw new PrintPayloadInvalidException("E_TPL_IMAGE_INVALID: 图片内容无法解码");
            }
        }

        /// <summary>字体映射（测试据此断言 small/normal/large 有明确差异）</summary>
        internal static float PointSize(string? size) => size switch
        {
            "small" => 7.5f,
            "large" => 11f,
            _ => 8.5f,
        };

        /// <summary>V2 版式排版（坐标单位 1/100 英寸，与打印一致）</summary>
        internal static void Render(Graphics g, RectangleF area, ReceiptDto r, TicketLayoutDto layout)
        {
            Validate(layout);
            g.TextRenderingHint = TextRenderingHint.SingleBitPerPixelGridFit;
            g.SmoothingMode = SmoothingMode.None;
            g.InterpolationMode = InterpolationMode.NearestNeighbor;

            float leftX = area.Left + 12f;
            float W = area.Width - 20f;
            float y = area.Top + 4f;
            float up = g.DpiX > 0f ? 100f / g.DpiX : 1f;

            ReceiptContextDto ctx = r.Context ?? BuildContext(r);
            var flags = new Dictionary<string, bool>(StringComparer.Ordinal);
            foreach (var f in layout.Fields ?? new List<TicketFieldLayoutDto>())
            {
                if (f == null || string.IsNullOrWhiteSpace(f.K)) continue;
                flags[f.K] = f.On != 0;
            }
            bool guest = string.Equals(TicketType(layout), "guest", StringComparison.Ordinal)
                || string.Equals(r.DocType, "guest", StringComparison.OrdinalIgnoreCase);

            using var fSmall = ReceiptFonts.Base(7.5f, FontStyle.Regular);
            using var fNormal = ReceiptFonts.Base(8.5f, FontStyle.Regular);
            using var fLarge = ReceiptFonts.Base(11f, FontStyle.Bold);

            var fields = (layout.Fields ?? new List<TicketFieldLayoutDto>())
                .Where(f => f != null && !string.IsNullOrWhiteSpace(f.K))
                .OrderBy(f => f.Order)
                .ToList();

            foreach (var field in fields)
            {
                if (field.On == 0) continue;
                string key = field.K;
                if (ItemFlagKeys.Contains(key)) continue;
                if (guest && GuestForbidden.Contains(key)) continue;
                // 离线统一隐私：所有会员敏感字段强制隐藏（与缓存 privacy 开关无关）
                if (r.OfflinePrivacy && Sensitive.Contains(key)) continue;

                Font font = fontFor(field.FontSize, fSmall, fNormal, fLarge);
                string align = NormalizeAlign(field.Align);

                if (key == "image")
                {
                    y = DrawImage(g, layout, leftX, W, y, up);
                    continue;
                }
                if (key == "items")
                {
                    y = DrawItems(g, ctx, flags, font, leftX, W, y, up, align, guest);
                    continue;
                }

                (string label, string value)? pair = Value(key, field.Text, ctx, layout.Type, field.Privacy != 0);
                if (pair == null) continue;
                string text = pair.Value.label.Length > 0 ? pair.Value.label + " " + pair.Value.value : pair.Value.value;
                if (string.IsNullOrWhiteSpace(text)) continue;
                y = DrawAligned(g, text, font, leftX, W, y, align, up);
            }
        }

        /// <summary>
        /// 测试/诊断用：返回该版式实际会画出的文本行（不含图片光栅）。
        /// 与 Render 共用同一套字段取值与菜品列语义，便于断言隐私/客单裁剪。
        /// </summary>
        internal static List<string> VisibleText(ReceiptDto r, TicketLayoutDto layout)
        {
            Validate(layout);
            ReceiptContextDto ctx = r.Context ?? BuildContext(r);
            var flags = new Dictionary<string, bool>(StringComparer.Ordinal);
            foreach (var f in layout.Fields ?? new List<TicketFieldLayoutDto>())
            {
                if (f == null || string.IsNullOrWhiteSpace(f.K)) continue;
                flags[f.K] = f.On != 0;
            }
            bool guest = string.Equals(TicketType(layout), "guest", StringComparison.Ordinal)
                || string.Equals(r.DocType, "guest", StringComparison.OrdinalIgnoreCase);
            var outLines = new List<string>();
            foreach (var field in (layout.Fields ?? new List<TicketFieldLayoutDto>())
                         .Where(f => f != null && !string.IsNullOrWhiteSpace(f.K))
                         .OrderBy(f => f.Order))
            {
                if (field.On == 0) continue;
                string key = field.K;
                if (ItemFlagKeys.Contains(key)) continue;
                if (guest && GuestForbidden.Contains(key)) continue;
                if (r.OfflinePrivacy && Sensitive.Contains(key)) continue;
                if (key == "image")
                {
                    if (layout.Image != null && layout.Image.On != 0) outLines.Add("[图片]");
                    continue;
                }
                if (key == "items")
                {
                    int idx = 0;
                    foreach (var it in ctx.Items ?? new List<ReceiptContextItemDto>())
                    {
                        if (it == null || string.IsNullOrWhiteSpace(it.Name)) continue;
                        idx++;
                        var parts = ItemParts(it, idx, flags, guest);
                        outLines.Add(parts.display);
                        if (parts.numLine.Length > 0) outLines.Add(parts.numLine);
                        if (parts.note.Length > 0) outLines.Add(parts.note);
                        outLines.AddRange(parts.combo);
                    }
                    continue;
                }
                var pair = Value(key, field.Text, ctx, layout.Type, field.Privacy != 0);
                if (pair == null) continue;
                string text = pair.Value.label.Length > 0
                    ? pair.Value.label + " " + pair.Value.value
                    : pair.Value.value;
                if (!string.IsNullOrWhiteSpace(text)) outLines.Add(text);
            }
            return outLines;
        }

        /// <summary>单据类型（layout.type 优先；旧调用方按 docType 兜底）</summary>
        internal static string TicketType(TicketLayoutDto layout)
        {
            if (!string.IsNullOrWhiteSpace(layout.Type)) return layout.Type;
            return "settle";
        }

        /// <summary>票面标题（与 PHP/预览一致，按收银端语言本地化）</summary>
        internal static string DocTitle(string ticketType, string docType)
        {
            string d = (docType ?? string.Empty).Trim().ToLowerInvariant();
            if (ticketType == "cancel_refund") return d == "cancel" ? L.T("DocCancelShort") : L.T("DocRefund");
            if (ticketType == "settle" && d == "prebill") return L.T("DocPrebill");
            return ticketType switch
            {
                "settle" => L.T("DocSettle"),
                "guest" => L.T("DocGuestShort"),
                "recharge" => L.T("DocRecharge"),
                "kitchen" => L.T("DocKitchen"),
                _ => L.T("DocSettle"),
            };
        }

        /// <summary>从 ReceiptDto 组装上下文（local 打印入口；服务端上下文优先）。</summary>
        internal static ReceiptContextDto BuildContext(ReceiptDto r)
        {
            var ctx = new ReceiptContextDto
            {
                Type = TicketTypeForDoc(r.DocType),
                DocType = r.DocType ?? string.Empty,
                ShopName = r.ShopName ?? string.Empty,
                Subtitle = r.Subtitle ?? string.Empty,
                PickupNo = r.PickupNo ?? string.Empty,
                TableNo = r.TableNo ?? string.Empty,
                People = r.People,
                Source = r.Source ?? string.Empty,
                OrderNo = r.OrderNo ?? string.Empty,
                OrderTime = r.OrderTime ?? string.Empty,
                MemberCardNo = r.MemberCardNo ?? string.Empty,
                MemberFaceNo = r.MemberFaceNo ?? string.Empty,
                MemberName = r.MemberName ?? string.Empty,
                MemberLevel = r.MemberLevel ?? string.Empty,
                MemberPhone = r.MemberPhone ?? string.Empty,
                Balance = r.Balance > 0.0005 ? Money(r.Balance) : string.Empty,
                Points = r.Points ?? string.Empty,
                Remark = r.Remark ?? string.Empty,
                OperatedAt = string.IsNullOrWhiteSpace(r.PrintedAt)
                    ? DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture)
                    : r.PrintedAt,
                Operator = r.Operator ?? string.Empty,
                Waiter = r.Waiter ?? string.Empty,
                Contact = string.IsNullOrWhiteSpace(r.Contact) ? (r.Phone ?? string.Empty) : r.Contact,
                Address = r.Address ?? string.Empty,
                Footer = r.Footer ?? string.Empty,
            };

            ctx.Items = (r.Items ?? new List<ReceiptItemDto>()).Select(it => new ReceiptContextItemDto
            {
                Name = it.Name ?? string.Empty,
                Spec = it.Spec ?? string.Empty,
                Unit = string.Empty,
                Qty = (int)Math.Round(it.Qty),
                Price = Money(it.Price),
                Amount = Money(it.Amount > 0.005 ? it.Amount : it.Price * it.Qty),
                Note = it.Note ?? string.Empty,
                Addon = it.Addon ?? string.Empty,
                Taste = it.Taste ?? string.Empty,
                SkuName = it.SkuName ?? string.Empty,
            }).ToList();

            double discount = r.Discount > 0.005
                ? r.Discount
                : Math.Round(r.PromoAmount + r.MemberDiscount, 2);
            ctx.Total = r.TotalAmount > 0.005 ? Money(r.TotalAmount) : string.Empty;
            ctx.Discount = discount > 0.005 ? Money(discount) : string.Empty;
            ctx.CouponDiscount = r.CouponDiscount > 0.005 ? Money(r.CouponDiscount) : string.Empty;
            ctx.EarnPoints = r.EarnPoints ?? string.Empty;
            ctx.AmountDue = r.TotalAmount > 0.005 ? Money(r.TotalAmount) : string.Empty;
            // 充值单支付信息 = 付款方式 + 本金（与 PHP ReceiptContext 一致）
            ctx.Payment = TicketTypeForDoc(r.DocType) == "recharge" && r.RechargeAmount > 0.005
                ? ((r.PayMethod ?? string.Empty).Trim() + " " + Money(r.RechargeAmount)).Trim()
                : BuildPayment(r);
            ctx.RefundTotal = r.RefundTotal > 0.005 ? Money(r.RefundTotal) : string.Empty;
            ctx.RefundMethod = r.RefundMethod ?? string.Empty;
            ctx.RechargeAmount = r.RechargeAmount > 0.005 ? Money(r.RechargeAmount) : string.Empty;
            ctx.GiftAmount = r.GiftAmount > 0.005 ? Money(r.GiftAmount) : string.Empty;
            ctx.GiftPoints = r.GiftPoints ?? string.Empty;
            double credited = r.CreditedAmount > 0.005
                ? r.CreditedAmount
                : Math.Round(r.RechargeAmount + r.GiftAmount, 2);
            ctx.CreditedAmount = credited > 0.005 ? Money(credited) : string.Empty;
            return ctx;
        }

        internal static string TicketTypeForDoc(string? docType)
        {
            string d = (docType ?? string.Empty).Trim().ToLowerInvariant();
            if (d is "cancel" or "refund") return "cancel_refund";
            if (d is "settle" or "prebill") return "settle";
            if (d == "recharge") return "recharge";
            if (d == "guest") return "guest";
            return "kitchen";
        }

        // ===================== 字段取值（与 PHP TicketV2Renderer 对齐） =====================

        private static (string label, string value)? Value(
            string key, string text, ReceiptContextDto ctx, string type, bool privacy)
        {
            string V(string v) => v ?? string.Empty;
            bool Has(string v) => !string.IsNullOrWhiteSpace(v);
            string Mask(string k, string v)
            {
                if (!privacy || !Sensitive.Contains(k)) return v;
                if ((ctx.Masked ?? new List<string>()).Contains(k)) return v;   // 服务端已脱敏
                return MaskField(k, v);
            }

            string L(string k) => CashRegister.L.T("TplField_" + k);

            switch (key)
            {
                case "docType": return ("", DocTitle(type, ctx.DocType));
                case "shopName": return Has(V(ctx.ShopName)) ? ("", V(ctx.ShopName)) : null;
                case "subtitle":
                    {
                        string v = Has(text) ? text : V(ctx.Subtitle);
                        return Has(v) ? ("", v) : null;
                    }
                case "pickupNo": return Has(ctx.PickupNo) ? (L("pickupNo"), V(ctx.PickupNo)) : null;
                case "tableNo": return Has(ctx.TableNo) ? (L("tableNo"), V(ctx.TableNo)) : null;
                case "people": return ctx.People > 0 ? ("", CashRegister.L.T("TplPeopleLine", ctx.People)) : null;
                case "source": return Has(ctx.Source) ? (L("source"), V(ctx.Source)) : null;
                case "orderNo": return Has(ctx.OrderNo) ? (L("orderNo"), V(ctx.OrderNo)) : null;
                case "orderTime": return Has(ctx.OrderTime) ? (L("orderTime"), V(ctx.OrderTime)) : null;
                case "memberCardNo": return Has(ctx.MemberCardNo) ? (L("memberCardNo"), Mask("memberCardNo", V(ctx.MemberCardNo))) : null;
                case "memberFaceNo": return Has(ctx.MemberFaceNo) ? (L("memberFaceNo"), Mask("memberFaceNo", V(ctx.MemberFaceNo))) : null;
                case "memberName": return Has(ctx.MemberName) ? (L("memberName"), Mask("memberName", V(ctx.MemberName))) : null;
                case "memberLevel": return Has(ctx.MemberLevel) ? (L("memberLevel"), V(ctx.MemberLevel)) : null;
                case "memberPhone": return Has(ctx.MemberPhone) ? (L("memberPhone"), Mask("memberPhone", V(ctx.MemberPhone))) : null;
                case "balance": return Has(ctx.Balance) ? (L("balance"), V(ctx.Balance)) : null;
                case "points": return Has(ctx.Points) ? (L("points"), V(ctx.Points)) : null;
                case "receiver": return Has(ctx.Receiver) ? (L("receiver"), V(ctx.Receiver)) : null;
                case "receiverPhone":
                    return Has(ctx.ReceiverPhone) ? (L("receiverPhone"), Mask("receiverPhone", V(ctx.ReceiverPhone))) : null;
                case "deliveryAddress": return Has(ctx.DeliveryAddress) ? (L("deliveryAddress"), V(ctx.DeliveryAddress)) : null;
                case "deliveryTime": return Has(ctx.DeliveryTime) ? (L("deliveryTime"), V(ctx.DeliveryTime)) : null;
                case "itemCount":
                    {
                        int qty = (ctx.Items ?? new List<ReceiptContextItemDto>()).Sum(x => x.Qty);
                        return qty > 0 ? ("", CashRegister.L.T("TplItemCountLine", qty)) : null;
                    }
                case "total": return Has(ctx.Total) ? (L("total"), V(ctx.Total)) : null;
                case "discount": return Positive(ctx.Discount) ? (L("discount"), "-" + V(ctx.Discount)) : null;
                case "couponDiscount": return Positive(ctx.CouponDiscount) ? (L("couponDiscount"), "-" + V(ctx.CouponDiscount)) : null;
                case "earnPoints": return Has(ctx.EarnPoints) ? (L("earnPoints"), V(ctx.EarnPoints)) : null;
                case "amountDue": return Has(ctx.AmountDue) ? (L("amountDue"), V(ctx.AmountDue)) : null;
                case "payment": return Has(ctx.Payment) ? (L("payment"), V(ctx.Payment)) : null;
                case "refundTotal": return Has(ctx.RefundTotal) ? (L("refundTotal"), V(ctx.RefundTotal)) : null;
                case "refundMethod": return Has(ctx.RefundMethod) ? (L("refundMethod"), V(ctx.RefundMethod)) : null;
                case "rechargeAmount": return Has(ctx.RechargeAmount) ? (L("rechargeAmount"), V(ctx.RechargeAmount)) : null;
                case "giftAmount": return Has(ctx.GiftAmount) ? (L("giftAmount"), V(ctx.GiftAmount)) : null;
                case "giftPoints": return Has(ctx.GiftPoints) ? (L("giftPoints"), V(ctx.GiftPoints)) : null;
                case "creditedAmount": return Has(ctx.CreditedAmount) ? (L("creditedAmount"), V(ctx.CreditedAmount)) : null;
                case "remark": return Has(ctx.Remark) ? (L("remark"), V(ctx.Remark)) : null;
                case "operatedAt": return Has(ctx.OperatedAt) ? (L("operatedAt"), V(ctx.OperatedAt)) : null;
                case "operator": return Has(ctx.Operator) ? (L("operator"), V(ctx.Operator)) : null;
                case "waiter": return Has(ctx.Waiter) ? (L("waiter"), V(ctx.Waiter)) : null;
                case "contact": return Has(ctx.Contact) ? (L("contact"), V(ctx.Contact)) : null;
                case "address": return Has(ctx.Address) ? (L("address"), V(ctx.Address)) : null;
                case "footer":
                    {
                        string v = Has(text) ? text : V(ctx.Footer);
                        return Has(v) ? ("", v) : null;
                    }
            }
            return null;
        }

        // ===================== 绘制 =====================

        private static float DrawItems(
            Graphics g, ReceiptContextDto ctx, Dictionary<string, bool> flags,
            Font font, float leftX, float W, float y, float up, string align, bool guest)
        {
            bool nameOwnLine = flags.TryGetValue("itemNameOwnLine", out bool v2) && v2;
            if (guest)
            {
                // 客单永不显示金额（即使版式被注入 unitPrice/subtotal）
                flags = new Dictionary<string, bool>(flags, StringComparer.Ordinal)
                {
                    ["unitPrice"] = false,
                    ["subtotal"] = false,
                };
            }

            int idx = 0;
            foreach (var it in ctx.Items ?? new List<ReceiptContextItemDto>())
            {
                if (it == null || string.IsNullOrWhiteSpace(it.Name)) continue;
                idx++;
                var parts = ItemParts(it, idx, flags, guest);

                if (nameOwnLine)
                {
                    y = DrawAligned(g, parts.display, font, leftX, W, y, align, up);
                    if (parts.numLine.Length > 0)
                        y = DrawAligned(g, parts.numLine, font, leftX, W, y, "right", up);
                }
                else
                {
                    y = DrawLeftRight(g, parts.display, parts.numLine, font, leftX, W, y, align, up);
                }

                if (parts.note.Length > 0)
                    y = DrawAligned(g, parts.note, font, leftX, W, y, "left", up);
                foreach (var combo in parts.combo)
                    y = DrawAligned(g, combo, font, leftX, W, y, "left", up);
            }
            return y;
        }

        /// <summary>单个菜品的展示文本（Render 与 VisibleText 共用；客单强制无金额）</summary>
        private static (string display, string numLine, string note, List<string> combo) ItemParts(
            ReceiptContextItemDto it, int idx, Dictionary<string, bool> flags, bool guest)
        {
            bool showNo = flags.TryGetValue("itemNo", out bool v1) && v1;
            bool showQty = flags.TryGetValue("qty", out bool v3) && v3;
            bool showUnitPrice = flags.TryGetValue("unitPrice", out bool v4) && v4;
            bool showSubtotal = flags.TryGetValue("subtotal", out bool v5) && v5;
            bool showUnit = flags.TryGetValue("qtyUnit", out bool v6) && v6;
            bool qtyFirst = flags.TryGetValue("qtyBeforePrice", out bool v7) && v7;
            bool showNote = flags.TryGetValue("itemNote", out bool v8) && v8;
            bool showCombo = flags.TryGetValue("comboDetail", out bool v9) && v9;
            if (guest)
            {
                showUnitPrice = false;
                showSubtotal = false;
            }

            string display = (showNo ? idx + ". " : "") + it.Name;
            if (!string.IsNullOrWhiteSpace(it.Spec)) display += "（" + it.Spec + "）";
            string qtyText = showQty ? it.Qty + (showUnit && !string.IsNullOrWhiteSpace(it.Unit) ? it.Unit : "") : "";
            string priceText = showUnitPrice ? it.Price ?? "" : "";
            string amountText = showSubtotal ? it.Amount ?? "" : "";
            var nums = new List<string>();
            if (qtyFirst)
            {
                if (qtyText.Length > 0) nums.Add("x" + qtyText);
                if (priceText.Length > 0) nums.Add("@" + priceText);
            }
            else
            {
                if (priceText.Length > 0) nums.Add("@" + priceText);
                if (qtyText.Length > 0) nums.Add("x" + qtyText);
            }
            if (amountText.Length > 0) nums.Add(amountText);

            string note = showNote && !string.IsNullOrWhiteSpace(it.Note)
                ? CashRegister.L.T("TplField_itemNote") + ": " + it.Note.Trim() : "";
            var combos = new List<string>();
            // 加料/做法/SKU 必须随菜品打印（长文本由 DrawAligned 折行）
            if (!string.IsNullOrWhiteSpace(it.Addon)) combos.Add("+ " + it.Addon.Trim());
            if (!string.IsNullOrWhiteSpace(it.Taste))
                combos.Add(CashRegister.L.T("TplField_taste") + ": " + it.Taste.Trim());
            if (!string.IsNullOrWhiteSpace(it.SkuName)) combos.Add(it.SkuName.Trim());
            if (showCombo && it.ComboItems != null)
            {
                foreach (var sub in it.ComboItems)
                {
                    if (sub == null || string.IsNullOrWhiteSpace(sub.Name)) continue;
                    combos.Add("- " + sub.Name);
                }
            }
            return (display, string.Join("  ", nums), note, combos);
        }

        private static float DrawImage(Graphics g, TicketLayoutDto layout, float leftX, float W, float y, float up)
        {
            if (layout.Image == null || layout.Image.On == 0) return y;
            using var img = DecodeImage(layout.Image.DataUrl)
                ?? throw new PrintPayloadInvalidException("E_TPL_IMAGE_INVALID: 图片内容无法解码");
            float maxW = Math.Max(10f, W);
            float scale = Math.Min(1f, maxW / Math.Max(1, img.Width));
            float w = img.Width * scale;
            float h = img.Height * scale;
            float x = leftX + (W - w) / 2f;
            g.DrawImage(img, x, y, w, h);
            return y + h + 2f;
        }

        private static float DrawAligned(Graphics g, string text, Font f, float leftX, float W,
                                         float y, string align, float up)
        {
            if (string.IsNullOrWhiteSpace(text)) return y;
            SizeF sz = ReceiptText.MeasureWrapped(g, text, f, W, up);
            StringAlignment sa = align switch
            {
                "center" => StringAlignment.Center,
                "right" => StringAlignment.Far,
                _ => StringAlignment.Near,
            };
            ReceiptText.DrawWrapped(g, text, f,
                new RectangleF(leftX, y, W, sz.Height), sa, up);
            return y + sz.Height + 1.2f;
        }

        private static float DrawLeftRight(Graphics g, string left, string right, Font f,
                                           float leftX, float W, float y, string align, float up)
        {
            if (string.IsNullOrWhiteSpace(right))
                return DrawAligned(g, left, f, leftX, W, y, align, up);
            SizeF szr = ReceiptText.MeasureLine(g, right, f, up);
            float maxLeft = Math.Max(10f, W - szr.Width - 6f);
            SizeF szl = ReceiptText.MeasureWrapped(g, left, f, maxLeft, up);
            ReceiptText.DrawWrapped(g, left, f,
                new RectangleF(leftX, y, maxLeft, szl.Height), StringAlignment.Near, up);
            ReceiptText.DrawLineRight(g, right, f, leftX + W, y, up);
            return y + Math.Max(szl.Height, szr.Height) + 1.2f;
        }

        // ===================== 隐私 / 图片 / 格式化 =====================

        internal static string MaskField(string key, string value)
        {
            return key switch
            {
                "memberPhone" or "receiverPhone" => MaskPhone(value),
                "memberName" => MaskName(value),
                _ => MaskCard(value),
            };
        }

        internal static string MaskPhone(string value)
        {
            value = (value ?? string.Empty).Trim();
            if (value.Length == 0) return "";
            string digits = new(value.Where(char.IsDigit).ToArray());
            if (digits.Length >= 11) return digits.Substring(0, 3) + "****" + digits.Substring(digits.Length - 4);
            if (digits.Length >= 7) return digits.Substring(0, 2) + "****" + digits.Substring(digits.Length - 2);
            return new string('*', Math.Max(0, value.Length - 1)) + value.Substring(value.Length - 1);
        }

        internal static string MaskName(string value)
        {
            value = (value ?? string.Empty).Trim();
            if (value.Length <= 1) return value;
            return value[0] + new string('*', value.Length - 1);
        }

        internal static string MaskCard(string value)
        {
            value = (value ?? string.Empty).Trim();
            if (value.Length == 0) return "";
            if (value.Length <= 8) return value[0] + new string('*', Math.Max(0, value.Length - 1));
            return value.Substring(0, 4) + new string('*', Math.Max(0, value.Length - 8))
                + value.Substring(value.Length - 4);
        }

        private static Image? DecodeImage(string? dataUrl)
        {
            if (string.IsNullOrWhiteSpace(dataUrl)) return null;
            int comma = dataUrl.IndexOf(',');
            if (comma <= 0) return null;
            string meta = dataUrl.Substring(0, comma);
            if (!meta.StartsWith("data:image/", StringComparison.OrdinalIgnoreCase)) return null;
            try
            {
                byte[] bytes = Convert.FromBase64String(dataUrl.Substring(comma + 1));
                using var ms = new MemoryStream(bytes);
                using var tmp = Image.FromStream(ms);
                return new Bitmap(tmp);
            }
            catch
            {
                return null;
            }
        }

        private static Font fontFor(string? size, Font small, Font normal, Font large)
            => size switch { "small" => small, "large" => large, _ => normal };

        private static string NormalizeAlign(string? align)
            => align is "center" or "right" ? align : "left";

        private static bool Positive(string? s)
            => double.TryParse(s, NumberStyles.Any, CultureInfo.InvariantCulture, out double v) && v > 0.005;

        private static string Money(double n)
            => Math.Round(n, 2).ToString("0.00", CultureInfo.InvariantCulture);

        private static string BuildPayment(ReceiptDto r)
        {
            if (!string.IsNullOrWhiteSpace(r.PayMethod))
            {
                return r.TotalAmount > 0.005
                    ? r.PayMethod.Trim() + " " + Money(r.TotalAmount)
                    : r.PayMethod.Trim();
            }
            var parts = (r.Payments ?? new List<ReceiptPaymentDto>())
                .Where(p => p != null && !string.IsNullOrWhiteSpace(p.Method))
                .Select(p => p.Method.Trim() + " " + Money(p.Amount + p.BalanceUsed))
                .ToList();
            return string.Join(" + ", parts);
        }
    }

    /// <summary>打印载荷结构非法（模板损坏/图片不可读）：必须在 spool 前失败。</summary>
    internal sealed class PrintPayloadInvalidException : Exception
    {
        public PrintPayloadInvalidException(string message) : base(message) { }
    }
}
