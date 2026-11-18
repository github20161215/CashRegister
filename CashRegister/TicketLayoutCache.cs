using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace CashRegister
{
    /// <summary>
    /// 生效小票版式的本机缓存（2026-11-18 离线隐私加固）。
    ///
    /// 目的：门店已开启模板隐私保护时，网络失败不能回落到打印原始会员姓名/手机号。
    /// 策略：
    ///   · 每次 tpl-layout 成功（含 hasTemplate=false）都落盘；
    ///   · 离线时用最后一次「有模板」的版式承载非敏感字段；
    ///   · 离线统一由调用方置 OfflinePrivacy=true，会员敏感字段一律隐藏
    ///     （不依赖缓存里的 privacy 开关，避免另一台设备改策略后的时间窗）；
    ///   · 无缓存/缓存损坏时同样走 OfflinePrivacy，绝不拿裸数据出票。
    /// </summary>
    internal static class TicketLayoutCache
    {
        private const int Version = 1;
        private static readonly object Gate = new();

        /// <summary>测试可覆盖的缓存路径</summary>
        internal static string CachePath { get; set; } =
            Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "ticket-layout-cache.json");

        internal sealed class Entry
        {
            public bool HasTemplate { get; set; }
            public TicketLayoutDto? Layout { get; set; }
            public string ImageDataUrl { get; set; } = string.Empty;
            public string CachedAt { get; set; } = string.Empty;
        }

        private sealed class FileModel
        {
            public int Version { get; set; }
            public Dictionary<string, Entry> Entries { get; set; } = new();
        }

        /// <summary>读取缓存；不存在/损坏返回 false（调用方按「未知」脱敏兜底）</summary>
        internal static bool TryGet(string key, out Entry entry)
        {
            entry = new Entry();
            if (string.IsNullOrWhiteSpace(key)) return false;
            lock (Gate)
            {
                try
                {
                    string path = CachePath;
                    if (!File.Exists(path)) return false;
                    var model = JsonSerializer.Deserialize<FileModel>(File.ReadAllText(path), JsonOpts);
                    if (model == null || model.Version != Version
                        || model.Entries == null || !model.Entries.TryGetValue(key, out var hit) || hit == null)
                        return false;
                    entry = hit;
                    return true;
                }
                catch
                {
                    return false;   // 损坏缓存按未知处理（脱敏兜底）
                }
            }
        }

        /// <summary>写入/覆盖某类型的缓存（原子替换，失败静默：缓存不是出票前置条件）</summary>
        internal static void Set(string key, bool hasTemplate, TicketLayoutDto? layout, string imageDataUrl)
        {
            if (string.IsNullOrWhiteSpace(key)) return;
            lock (Gate)
            {
                try
                {
                    string path = CachePath;
                    var model = new FileModel { Version = Version };
                    if (File.Exists(path))
                    {
                        try
                        {
                            var old = JsonSerializer.Deserialize<FileModel>(File.ReadAllText(path), JsonOpts);
                            if (old != null && old.Version == Version && old.Entries != null)
                                model.Entries = old.Entries;
                        }
                        catch { /* 旧缓存损坏：重建 */ }
                    }
                    model.Entries[key] = new Entry
                    {
                        HasTemplate = hasTemplate,
                        Layout = hasTemplate ? layout : null,
                        ImageDataUrl = hasTemplate ? (imageDataUrl ?? string.Empty) : string.Empty,
                        CachedAt = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss"),
                    };
                    // 控制文件体积：只保留最近 12 个键
                    if (model.Entries.Count > 12)
                    {
                        foreach (var k in model.Entries
                                     .OrderByDescending(x => x.Value?.CachedAt ?? string.Empty)
                                     .Skip(12).Select(x => x.Key).ToList())
                            model.Entries.Remove(k);
                    }
                    var dir = Path.GetDirectoryName(path);
                    if (!string.IsNullOrWhiteSpace(dir)) Directory.CreateDirectory(dir);
                    string tmp = path + ".tmp";
                    File.WriteAllText(tmp, JsonSerializer.Serialize(model, JsonOpts));
                    if (File.Exists(path)) File.Replace(tmp, path, null);
                    else File.Move(tmp, path);
                }
                catch { /* 缓存写入失败不影响出票；下次再试 */ }
            }
        }

        private static readonly JsonSerializerOptions JsonOpts = new()
        {
            PropertyNameCaseInsensitive = true,
            PropertyNamingPolicy = JsonNamingPolicy.CamelCase,
            DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull,
            WriteIndented = false,
        };
    }
}
