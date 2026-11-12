import Drawer from "@/app/layouts/components/drawer";
import { PencilIcon, PencilSquareIcon } from "@heroicons/react/24/outline";
import React, { useEffect, useState } from "react";
import { update_users_thunk } from "../redux/users.thunk";
import store from "@/app/store/store";
import Modal from "antd/es/modal/Modal";
import { Select, Checkbox, Radio, message } from "antd";
import Input from "@/app/layouts/components/input";

export default function UserEditSection({ data }) {
    const [isModalOpen, setIsModalOpen] = useState(false);
    const [form, setForm] = useState({});
    const [isActive, setIsActive] = useState(false);
    const [loading, setLoading] = useState(false);
    const [messageApi, contextHolder] = message.useMessage();

    const handleCancel = () => {
        if (loading) return; // Prevent closing while submitting
        setIsModalOpen(!isModalOpen);
    };

    useEffect(() => {
        const activeStatus = Number(data?.role_id || 0) !== 0;

        setForm({
            ...(data || {}),
            is_active: activeStatus,
        });
        setIsActive(activeStatus);
    }, [data]);

    async function handleOk() {
        setLoading(true);
        try {
            await store.dispatch(update_users_thunk(form));
            setIsModalOpen(false);
            messageApi.success("Updated Successfully!");
        } catch (error) {
            messageApi.error("Failed to update user.");
        } finally {
            setLoading(false);
        }
    }

    const showModal = () => {
        setIsModalOpen(true);
    };

    function formHandler(value, name) {
        if ((value || value === "") && name) {
            setForm((prev) => ({
                ...prev,
                [name]: value,
            }));
        }
    }

    const handleCheckboxChange = (e) => {
        const checked = e.target.checked;
        setIsActive(checked);

        setForm((prev) => {
            const newRoleId = checked
                ? Number(prev?.role_id) === 1
                    ? 1
                    : 5
                : 0;

            return {
                ...prev,
                is_active: checked,
                role_id: newRoleId,
                agent_type:
                    checked && newRoleId === 1
                        ? null
                        : prev?.agent_type || "CSR",
            };
        });
    };

    const handleRadioChange = (e) => {
        const val = e.target.value; // 1 for Admin, 5 for Agent
        setForm((prev) => ({
            ...prev,
            role_id: val,
            agent_type:
                val === 1
                    ? null
                    : prev?.agent_type === null
                      ? "CSR"
                      : prev?.agent_type,
        }));
    };

    const handleSelectChange = (e) => {
        setForm((prev) => {
            const newRoleId = isActive ? (e === null ? 1 : 5) : 0;

            return {
                ...prev,
                agent_type: e,
                role_id: newRoleId,
            };
        });
    };

    return (
        <>
            <button onClick={showModal}>
                <PencilIcon className="h-5 text-green-500" />
            </button>
            {contextHolder}
            <Modal
                okText="Submit"
                title="Edit Account Information"
                open={isModalOpen}
                onOk={handleOk}
                onCancel={handleCancel}
                confirmLoading={loading}
                maskClosable={!loading}
                closable={!loading}
            >
                <div className="py-3 flex flex-col gap-4">
                    <Input
                        onChange={formHandler}
                        name="emp_id"
                        required={true}
                        value={form?.emp_id}
                        label="Employee ID"
                        type="text"
                        errorMessage="Employee ID is required"
                    />
                    <Input
                        onChange={formHandler}
                        name="email"
                        required={true}
                        value={form?.email}
                        label="Email"
                        type="email"
                        errorMessage="Email is required"
                    />
                    <Input
                        onChange={formHandler}
                        name="name"
                        required={true}
                        value={form?.name}
                        label="Fullname"
                        type="text"
                        errorMessage="Fullname is required"
                    />

                    {/* Active / Inactive Checkbox */}
                    <div className="flex items-center">
                        <Checkbox
                            checked={isActive}
                            onChange={handleCheckboxChange}
                        >
                            Is Active?
                        </Checkbox>
                    </div>

                    {/* Radio Group displayed only when active */}
                    {isActive && (
                        <div className="flex flex-col gap-1.5 mt-1">
                            <label className="text-xs font-medium text-gray-600">
                                Select Role Type:
                            </label>
                            <Radio.Group
                                onChange={handleRadioChange}
                                value={Number(form?.role_id) === 1 ? 1 : 5}
                            >
                                <Radio value={1}>Admin (Role 1)</Radio>
                                <Radio value={5}>Agent (Role 5)</Radio>
                            </Radio.Group>
                        </div>
                    )}
                    <Select
                        className="border border-gray-500 rounded-md"
                        size="large"
                        placeholder="Select Position"
                        optionFilterProp="label"
                        value={form?.agent_type}
                        onChange={handleSelectChange}
                        options={[
                            {
                                value: null,
                                label: "Admin",
                            },
                            {
                                value: "CSR",
                                label: "CSR",
                            },
                            {
                                value: "Warranty",
                                label: "Warranty Claim",
                            },
                            {
                                value: "Tech",
                                label: "Tech Support",
                            },
                            {
                                value: "Parts",
                                label: "Parts",
                            },
                        ]}
                    />
                </div>
            </Modal>
        </>
    );
}
